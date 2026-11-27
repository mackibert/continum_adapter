"""Local-only SMTP protocol tests. No backend config or real mail delivery."""
import base64
import email
import email.policy
import json
import pathlib
import socket
import ssl
import subprocess
import tempfile
import threading
import unittest

CLIENT = pathlib.Path(__file__).with_name("smtp_client.php")


class SmtpFixture:
    def __init__(self, scenario="ok", context=None, repeat=1):
        self.scenario = scenario
        self.context = context
        self.repeat = repeat
        self.commands = []
        self.messages = []
        self.errors = []
        self.tls_sockets = []
        self.server = socket.socket()
        self.server.bind(("127.0.0.1", 0))
        self.server.listen(2)
        self.server.settimeout(3)
        self.port = self.server.getsockname()[1]
        self.thread = threading.Thread(target=self.run, daemon=True)
        self.thread.start()

    def run(self):
        try:
            for _ in range(self.repeat):
                conn, _ = self.server.accept()
                conn.settimeout(3)
                try:
                    if self.scenario == "ssl":
                        conn = self.context.wrap_socket(conn, server_side=True)
                    self.dialog(conn)
                except (ssl.SSLError, ConnectionResetError, BrokenPipeError):
                    pass  # Expected for failed certificate or protocol checks.
                finally:
                    conn.close()
                    for tls_socket in self.tls_sockets:
                        tls_socket.close()
                    self.tls_sockets.clear()
        except socket.timeout:
            pass  # Input validation may reject before opening any socket.
        except Exception as exc:
            self.errors.append(str(exc))
        finally:
            self.server.close()

    def dialog(self, conn):
        def send(text):
            conn.sendall(text.encode("ascii"))

        if self.scenario == "incomplete_greeting":
            send("220-incomplete\r\n")
            return
        if self.scenario == "mixed_codes":
            send("220-first\r\n250 wrong-code\r\n")
            return
        if self.scenario == "no_crlf":
            send("220 missing terminator")
            return
        if self.scenario == "oversize_reply":
            send("220 " + "x" * 507 + "\r\n")
            return
        if self.scenario == "too_many_lines":
            send("220-continuation\r\n" * 101)
            return
        send("220 localhost fixture\r\n")
        stream = conn.makefile("rb")
        encrypted = self.scenario == "ssl"
        while True:
            line = stream.readline()
            if not line:
                return
            command = line.decode("ascii").rstrip("\r\n")
            self.commands.append(command)
            if command.startswith("EHLO "):
                if self.scenario in ("tls", "tls_no_dsn", "untrusted_tls"):
                    if encrypted:
                        send("250-localhost\r\n250-AUTH LOGIN\r\n"
                             + ("250 DSN\r\n" if self.scenario != "tls_no_dsn" else "250 SIZE 500000\r\n"))
                    else:
                        send("250-localhost\r\n250-DSN\r\n250 STARTTLS\r\n")
                elif self.scenario == "no_dsn":
                    send("250 localhost\r\n")
                elif self.scenario == "malformed_ehlo":
                    send("250-localhost\r\n250")
                    return
                else:
                    send("250-localhost\r\n250-AUTH LOGIN\r\n250 DSN\r\n")
            elif command == "STARTTLS":
                send("220 start TLS\r\n")
                stream.close()
                conn = self.context.wrap_socket(conn, server_side=True)
                self.tls_sockets.append(conn)
                stream = conn.makefile("rb")
                encrypted = True
            elif command == "AUTH LOGIN":
                send("334 VXNlcm5hbWU6\r\n")
                self.commands.append(stream.readline().decode().strip())
                send("334 UGFzc3dvcmQ6\r\n")
                self.commands.append(stream.readline().decode().strip())
                send("235 2.7.0 authenticated\r\n")
            elif command.startswith("MAIL FROM:"):
                send("250 2.1.0 sender ok\r\n")
            elif command.startswith("RCPT TO:"):
                code = {"rcpt_251": 251, "rcpt_252": 252, "reject": 550}.get(self.scenario, 250)
                send(f"{code} 2.1.5 recipient result\r\n")
                if code == 550:
                    return
            elif command == "DATA":
                send("354 end with dot\r\n")
                data = bytearray()
                while True:
                    part = stream.readline()
                    if part == b".\r\n":
                        break
                    if not part:
                        return
                    data.extend(part)
                self.messages.append(bytes(data))
                if self.scenario == "lost_final":
                    return
                if self.scenario == "timeout_final":
                    threading.Event().wait(1.5)
                    return
                if self.scenario == "incomplete_final":
                    send("250-accepted but no final line\r\n")
                    return
                if self.scenario == "data_reject":
                    send("554 5.7.1 rejected\r\n")
                    return
                send("250\r\n" if self.scenario == "bare_code" else "250 2.0.0 Ok: queued as ABC123DEF456\r\n")
                if self.scenario == "quit_lost":
                    return
            elif command == "QUIT":
                send("500 bad quit\r\n" if self.scenario == "quit_reject" else "221 bye\r\n")
                return
            else:
                raise AssertionError("Unexpected fixture command: " + command)

    def finish(self):
        self.thread.join(4)
        if self.thread.is_alive():
            raise AssertionError("SMTP fixture did not finish")
        if self.errors:
            raise AssertionError(self.errors)


class SmtpTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.directory = tempfile.TemporaryDirectory(prefix="dhs-mailer-tests-")
        cls.cert = pathlib.Path(cls.directory.name) / "cert.pem"
        key = pathlib.Path(cls.directory.name) / "key.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes",
                        "-keyout", str(key), "-out", str(cls.cert), "-days", "1",
                        "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1,DNS:localhost"],
                       check=True, capture_output=True)
        cls.context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        cls.context.load_cert_chain(cls.cert, key)

    @classmethod
    def tearDownClass(cls):
        cls.directory.cleanup()

    def send(self, scenario="ok", overrides=None, **input_data):
        fixture = SmtpFixture(scenario, self.context, input_data.get("repeat", 1))
        config = {"host": "127.0.0.1", "port": fixture.port, "secure": "none",
                  "from": "sender@example.invalid", "from_name": "Fixture äöü",
                  "user": "", "pass": "", "timeout": 1}
        config.update(overrides or {})
        args = ["php"]
        if scenario in ("tls", "tls_no_dsn", "ssl"):
            args += ["-d", f"openssl.cafile={self.cert}"]
        proc = subprocess.run(args + [str(CLIENT)], input=json.dumps({"config": config, **input_data}),
                              text=True, capture_output=True, timeout=10)
        fixture.finish()
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertEqual(proc.stderr, "", proc.stderr)
        return json.loads(proc.stdout), fixture

    def test_success_mime_ids_and_dsn(self):
        results, fixture = self.send(attachments=[{"content": "", "name": "leer.txt"},
                                                  {"content": "binary-test", "name": "Übersicht.pdf", "mime": "application/pdf"}])
        result = results[0]
        self.assertTrue(result["ok"])
        self.assertEqual(result["code"], 250)
        trace = result["trace"][0]
        self.assertEqual(trace["status"], "accepted")
        self.assertEqual(trace["queue_id"], "ABC123DEF456")
        self.assertEqual(trace["delivery"], "unknown")
        self.assertIn("NOTIFY=SUCCESS,FAILURE,DELAY", "\n".join(fixture.commands))
        self.assertIn("RET=HDRS ENVID=" + trace["attempt_id"], "\n".join(fixture.commands))
        message = email.message_from_bytes(fixture.messages[0], policy=email.policy.default)
        self.assertEqual(message["Message-ID"], trace["message_id"])
        self.assertEqual(str(message["Subject"]), "SMTP-Test – äöü")
        self.assertEqual(message["To"], "recipient@example.invalid")
        self.assertFalse(message.defects)
        attachments = list(message.iter_attachments())
        self.assertEqual(len(attachments), 2)
        self.assertEqual(attachments[0].get_payload(decode=True), b"")
        self.assertEqual(attachments[1].get_payload(decode=True), b"binary-test")
        alternative = message.get_payload()[0]
        self.assertEqual(alternative.get_payload()[0].get_payload(decode=True), b".dot\n..two\nTest")
        self.assertEqual(message["From"].addresses[0].addr_spec, "sender@example.invalid")

    def test_acceptance_survives_quit_failure(self):
        for scenario in ("quit_lost", "quit_reject"):
            with self.subTest(scenario=scenario):
                results, _ = self.send(scenario)
                self.assertTrue(results[0]["ok"])
                self.assertEqual(results[0]["errors"], [])
                self.assertEqual(results[0]["trace"][0]["status"], "accepted")
                self.assertNotIn("FEHLER:", results[0]["log"])
                self.assertIn("warning:", results[0]["log"])

    def test_accepts_forwarded_recipient_codes(self):
        for scenario in ("rcpt_251", "rcpt_252"):
            with self.subTest(scenario=scenario):
                results, _ = self.send(scenario)
                self.assertTrue(results[0]["ok"])
                self.assertEqual(results[0]["code"], 250)

    def test_final_response_uncertainty(self):
        for scenario in ("lost_final", "timeout_final", "incomplete_final"):
            with self.subTest(scenario=scenario):
                results, _ = self.send(scenario)
                self.assertFalse(results[0]["ok"])
                self.assertEqual(results[0]["trace"][0]["status"], "unknown")
                self.assertIsNone(results[0]["code"])
                self.assertIn("Dublettenrisiko", results[0]["log"])

    def test_explicit_rejections(self):
        for scenario, code in (("reject", 550), ("data_reject", 554)):
            with self.subTest(scenario=scenario):
                results, _ = self.send(scenario)
                self.assertFalse(results[0]["ok"])
                self.assertEqual(results[0]["code"], code)
                self.assertEqual(results[0]["trace"][0]["status"], "failed")

    def test_malformed_responses_fail_closed(self):
        for scenario in ("incomplete_greeting", "mixed_codes", "no_crlf", "malformed_ehlo", "oversize_reply", "too_many_lines"):
            with self.subTest(scenario=scenario):
                results, fixture = self.send(scenario)
                self.assertFalse(results[0]["ok"])
                self.assertIsNone(results[0]["code"])
                self.assertEqual(fixture.messages, [])

    def test_code_only_final_reply_is_valid(self):
        results, _ = self.send("bare_code")
        self.assertTrue(results[0]["ok"])
        self.assertEqual(results[0]["code"], 250)

    def test_dsn_not_supported_or_disabled(self):
        for scenario, overrides in (("no_dsn", {}), ("ok", {"dsn": False})):
            with self.subTest(scenario=scenario):
                results, fixture = self.send(scenario, overrides)
                self.assertTrue(results[0]["ok"])
                self.assertNotIn("NOTIFY=", "\n".join(fixture.commands))
                self.assertNotIn("RET=", "\n".join(fixture.commands))

    def test_tls_authenticated_and_implicit_tls(self):
        for scenario, secure in (("tls", "tls"), ("ssl", "ssl"), ("tls_no_dsn", "tls")):
            with self.subTest(scenario=scenario):
                results, fixture = self.send(scenario, {"secure": secure, "user": "fixture-user", "pass": "fixture-password"})
                self.assertTrue(results[0]["ok"], results[0])
                self.assertNotIn("fixture-password", results[0]["log"])
                self.assertNotIn(base64.b64encode(b"fixture-password").decode(), results[0]["log"])
                self.assertIn("TLS", results[0]["log"])
                if scenario == "tls_no_dsn":
                    self.assertNotIn("NOTIFY=", "\n".join(fixture.commands))

    def test_untrusted_tls_and_missing_starttls_rejected(self):
        for scenario in ("untrusted_tls", "ok"):
            with self.subTest(scenario=scenario):
                results, fixture = self.send(scenario, {"secure": "tls", "user": "fixture-user", "pass": "fixture-password"})
                self.assertFalse(results[0]["ok"])
                self.assertFalse(any(command.startswith("AUTH") for command in fixture.commands))
                self.assertEqual(fixture.messages, [])

    def test_ids_unique_even_for_identical_resends(self):
        results, fixture = self.send(repeat=2)
        self.assertTrue(all(result["ok"] for result in results))
        ids = [email.message_from_bytes(message)["Message-ID"] for message in fixture.messages]
        self.assertEqual(len(set(ids)), 2)

    def test_logging_failure_does_not_turn_acceptance_into_failure(self):
        for log_failure in (False, True):
            with self.subTest(log_failure=log_failure):
                results, fixture = self.send(send_and_log=True, log_failure=log_failure)
                self.assertTrue(results[0]["ok"])
                self.assertEqual(results[0]["trace"][0]["status"], "accepted")
                self.assertEqual(len(fixture.messages), 1)
                if log_failure:
                    self.assertIn("Mailer-Protokollierung fehlgeschlagen", results[0]["logging_error"])
                    self.assertIn("nicht allein deshalb erneut senden", results[0]["errors"][0])
                else:
                    self.assertEqual(results[0]["logged_rows"], 1)
                    self.assertEqual(results[0]["errors"], [])

    def test_long_subject_folding(self):
        subject = "Ä" * 200
        results, fixture = self.send(subject=subject)
        self.assertTrue(results[0]["ok"])
        message = email.message_from_bytes(fixture.messages[0], policy=email.policy.default)
        self.assertEqual(str(message["Subject"]), subject)
        self.assertTrue(all(len(line) <= 998 for line in fixture.messages[0].split(b"\r\n")))

    def test_input_and_attachment_validation_before_connect(self):
        cases = [
            ({}, {"to": "recipient@example.invalid\r\nRCPT TO:<other@example.invalid>"}),
            ({}, {"to": "a@example.invalid,b@example.invalid"}),
            ({}, {"subject": "subject\nBcc: other@example.invalid"}),
            ({"from": "sender@example.invalid\r\nDATA"}, {}),
            ({"host": "127.0.0.1/path"}, {}),
            ({"secure": "bogus"}, {}),
            ({"user": "fixture-user", "pass": "fixture-password"}, {}),
            ({}, {"attachments": [{"path": "/does-not-exist"}]}),
            ({}, {"attachments": [{"content": "test", "mime": "text/plain\r\nInjected: yes"}]}),
            ({}, {"attachments": [{"content": "test", "name": "bad\r\nname"}]}),
        ]
        for overrides, input_data in cases:
            with self.subTest(overrides=overrides, input_data=input_data):
                results, fixture = self.send(overrides=overrides, **input_data)
                self.assertFalse(results[0]["ok"])
                self.assertEqual(results[0]["trace"][0]["status"], "failed")
                self.assertEqual(fixture.commands, [])
                self.assertTrue(results[0]["errors"])


if __name__ == "__main__":
    unittest.main()
