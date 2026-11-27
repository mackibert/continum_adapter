<?php
declare(strict_types=1);
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Regelwerk · Adress-Validierung</title>
<link rel="stylesheet" href="assets/style.css?v=20260813-2">
</head>
<body>
<header class="topbar">
  <div class="topbar-nav">
    <div>
      <h1>Regelwerk</h1>
      <p class="sub">Übersicht aller Prüfungen für Adresse und Namenszeilen mit kurzen Beispielen.</p>
    </div>
    <nav class="quicknav" aria-label="Seiten-Navigation">
      <a class="nav-pill" href="index.php">Zur Prüfung</a>
      <a class="nav-pill" href="#adresse">Adressregeln</a>
      <a class="nav-pill" href="#name">Namensregeln</a>
      <a class="nav-pill" href="#codes">Code-Lexikon</a>
      <a class="nav-pill" href="#properties">Properties</a>
    </nav>
  </div>
</header>

<main>
  <section class="rule-intro input-card">
    <h2>Wie das Regelwerk arbeitet</h2>
    <p>Das System bewertet pro Datensatz mit <strong>OK</strong>, <strong>Hinweis</strong> oder <strong>Fehler</strong>. Viele Regeln können Eingaben direkt korrigieren, ohne dass Daten verloren gehen.</p>
    <ul>
      <li><strong>OK:</strong> Formal konform.</li>
      <li><strong>Hinweis:</strong> Zulässig, aber auffällig oder stilistisch korrigiert.</li>
      <li><strong>Fehler:</strong> Inhaltlich problematisch (z. B. ungültige PLZ).</li>
    </ul>
  </section>

  <section id="adresse" class="rule-block">
    <h2>Adressprüfungen</h2>

    <article class="rule-card">
      <h3>Pflichtstruktur und Reihenfolge</h3>
      <p>Name/Firma, Straße oder Postfach, danach PLZ+Ort.</p>
      <pre>Eingabe:
Max Mustermann
10115 Berlin
Ackerstr. 12

Befund:
WARNING order (Straße muss vor PLZ Ort stehen)</pre>
    </article>

    <article class="rule-card">
  <h3>PLZ-Format und D-Präfix</h3>
  <p>PLZ muss 5-stellig sein; unzulässiges D- vor der PLZ wird entfernt.</p>
      <pre>Eingabe: D-10115 Berlin
Ergebnis: 10115 Berlin (Hinweis plz_prefix)</pre>
    </article>

    <article class="rule-card">
      <h3>PLZ-Existenz und PLZ-Ort-Abgleich</h3>
  <p>Offline-Abgleich gegen deutsches PLZ-Verzeichnis; unpassender Ort wird als Fehler gemeldet und bei eindeutigem Treffer korrigiert.</p>
      <pre>Eingabe: 10115 Hamburg
Befund: ERROR plz_ort_mismatch
Korrektur: 10115 Berlin</pre>
    </article>

    <article class="rule-card">
  <h3>Straßen-Schreibweise</h3>
  <p>Akzeptiert werden Straße/Strasse/Str.; verkürzte oder verformte Formen werden beanstandet.</p>
      <pre>Eingabe: Hauptstra. 12
Befund: ERROR street_spelling
Korrektur: Hauptstr. 12 (oder Hauptstraße je Property)</pre>
    </article>

    <article class="rule-card">
  <h3>Straßen-Existenz pro PLZ</h3>
  <p>Falls Straßendaten vorhanden sind, wird die Straße gegen das Verzeichnis der PLZ geprüft und ggf. auf amtliche Schreibweise gesetzt.</p>
      <pre>Eingabe: Georg-Glock-Straße 3 / 40474 Duesseldorf
Ergebnis: Georg-Glock-Str. 3 (Hinweis street_canonical)</pre>
    </article>

    <article class="rule-card">
      <h3>Hausnummer und Zusatz</h3>
      <p>Hausnummernzusatz wird großgeschrieben; optional mit oder ohne Leerzeichen vor dem Zusatz (steuerbar per Property).</p>
      <pre>Eingabe: 12a
Default: 12 A
Mit property house_number_suffix_space=false: 12A</pre>
    </article>

    <article class="rule-card">
      <h3>Hausnummer-Doppelung in CSV/Objektfeldern</h3>
      <p>Wenn dieselbe Nummer in Straße und Hausnummernfeld steht, wird sie nicht doppelt ausgegeben.</p>
      <pre>strasse="Ackerstr. 12", hausnummer="12"
Ergebnis: Ackerstr. 12 (kein "12 12")</pre>
    </article>

    <article class="rule-card">
      <h3>Landangabe</h3>
      <p>Bei Deutschland wird die Landzeile entfernt; bei Ausland gibt es einen Hinweis auf den eingeschränkten Prüfumfang.</p>
      <pre>Eingabe: Deutschland
Befund: INFO country_domestic (entfällt)</pre>
    </article>

    <article class="rule-card">
      <h3>Zeichensatz in Adresszeilen</h3>
      <p>Nicht-lateinische Sonderzeichen in Adresszeilen werden als Fehler markiert; ungewöhnliche ASCII-Symbole als Hinweis.</p>
      <pre>Eingabe: Max 🚀 Muster
Befund: ERROR charset</pre>
    </article>
  </section>

  <section id="name" class="rule-block">
    <h2>Namensprüfungen</h2>

    <article class="rule-card">
      <h3>Trim und Bindestrich-Normalisierung</h3>
      <p>Führende/nachgestellte Leerzeichen und fehlerhafte Trennzeichen werden bereinigt.</p>
      <pre>Eingabe: "  Heini _ Meier  "
Ergebnis: Heini-Meier</pre>
    </article>

    <article class="rule-card">
      <h3>Unicode-Muster für Namen</h3>
      <p>Empfohlenes Muster: Buchstaben/diakritische Zeichen, getrennt durch Leerzeichen, Apostroph oder Bindestrich.</p>
      <pre>Regex: ^[\p{L}\p{M}]+([\s\'\x{2019}\-][\p{L}\p{M}]+)*$</pre>
    </article>

    <article class="rule-card">
      <h3>Mononyme und Länge</h3>
      <p>Ein-Wort-Namen sind erlaubt; technische Längenwarnung erst außerhalb 1..255 Zeichen.</p>
      <pre>Eingabe: A
Befund: kein name_length-Fehler</pre>
    </article>

    <article class="rule-card">
      <h3>Mc-Regel</h3>
      <p>Beginnt ein Wort mit mc, wird der dritte Buchstabe groß gesetzt.</p>
      <pre>mcdonalds -> McDonalds
mcmaster -> McMaster</pre>
    </article>

    <article class="rule-card">
      <h3>Apostrophe</h3>
      <p>ASCII-Apostroph und typografischer Apostroph sind erlaubt.</p>
      <pre>O'Connor -> ok
D’Arcy -> ok</pre>
    </article>

    <article class="rule-card">
      <h3>Auffällige Zeichen in Namen</h3>
      <p>Ziffern und typische Code-Symbole werden nicht hart blockiert, aber als Hinweis markiert.</p>
      <pre>Eingabe: Max_1
Befund: INFO name_blocked_chars + INFO name_format</pre>
    </article>
  </section>

  <section id="properties" class="rule-block">
    <h2>Konfigurierbare Properties im API-Call</h2>
    <article class="rule-card">
      <h3>Defaults</h3>
      <pre>street_suffix = "str."
house_number_suffix_space = true</pre>
      <p>Wenn keine properties übergeben werden oder einzelne Felder fehlen, bleiben diese Defaults aktiv.</p>
    </article>

    <article class="rule-card">
      <h3>Beispiel-Request</h3>
      <pre>{
  "properties": {
    "street_suffix": "strasse",
    "house_number_suffix_space": false
  },
  "name": "Max Mustermann",
  "strasse": "Hauptstr.",
  "hausnummer": "12a",
  "plz": "10115",
  "ort": "Berlin"
}</pre>
      <p>Erwartete Ausgabe (Ausschnitt): <code>Hauptstraße 12A</code></p>
    </article>
  </section>

  <section id="codes" class="rule-block">
    <h2>Code-Lexikon (API protocol)</h2>

    <article class="rule-card">
      <h3>Adresscodes</h3>
      <div class="rule-table-wrap">
        <table class="rule-table">
          <thead>
            <tr><th>Code</th><th>Bedeutung</th><th>Beispiel</th></tr>
          </thead>
          <tbody>
            <tr><td>no_name</td><td>Kein Name/Firma erkannt.</td><td>"Ackerstr. 1 / 10115 Berlin"</td></tr>
            <tr><td>no_street</td><td>Keine Straße/Postfach-Zeile erkannt.</td><td>"Max Mustermann / 10115 Berlin"</td></tr>
            <tr><td>no_houseno</td><td>Hausnummer fehlt in Straßenzeile.</td><td>"Ackerstraße"</td></tr>
            <tr><td>plz_prefix</td><td>D- oder DE- vor PLZ entfernt.</td><td>"D-10115 Berlin"</td></tr>
            <tr><td>plz_format</td><td>PLZ nicht 5-stellig.</td><td>"1011 Berlin"</td></tr>
            <tr><td>plz_unknown</td><td>PLZ nicht im Verzeichnis.</td><td>"99999 Irgendwo"</td></tr>
            <tr><td>plz_ort_mismatch</td><td>Ort passt nicht zur PLZ.</td><td>"10115 Hamburg"</td></tr>
            <tr><td>plz_company</td><td>Großkunden-PLZ, Ort nicht prüfbar.</td><td>Sonder-PLZ</td></tr>
            <tr><td>street_spelling</td><td>Straßenform verstümmelt/falsch.</td><td>"Hauptstra. 12"</td></tr>
            <tr><td>street_abbr_dot</td><td>str ohne Punkt zu str. normiert.</td><td>"Bahnhofstr 7"</td></tr>
            <tr><td>street_canonical</td><td>Amtliche Schreibweise uebernommen.</td><td>"Georg-Glock-Straße" -> "Georg-Glock-Str."</td></tr>
            <tr><td>street_corrected</td><td>Ähnliche Straße als Korrektur genutzt.</td><td>Tippfehler im Straßennamen</td></tr>
            <tr><td>street_not_found</td><td>Straße in PLZ nicht auffindbar.</td><td>Nicht vorhandene Straße</td></tr>
            <tr><td>street_no_data</td><td>Keine Straßendaten für diese PLZ.</td><td>PLZ ohne Datenbasis</td></tr>
            <tr><td>street_no_check</td><td>Kurze/Sonder-Straße nicht auto-korrigiert.</td><td>"Q 4" (Mannheimer Quadrat)</td></tr>
            <tr><td>houseno_format</td><td>Hausnummernzusatz normiert.</td><td>"12a" -> "12 A" oder "12A"</td></tr>
            <tr><td>houseno_dedup</td><td>Doppelte Hausnummer entfernt.</td><td>"Ackerstr. 12" + hausnummer "12"</td></tr>
            <tr><td>order</td><td>Reihenfolge Straße/PLZ war vertauscht.</td><td>PLZ-Zeile vor Straße</td></tr>
            <tr><td>country_domestic</td><td>Land Deutschland entfernt.</td><td>Letzte Zeile "Deutschland"</td></tr>
            <tr><td>country_foreign</td><td>Ausland erkannt, ausserhalb Prüfumfang.</td><td>Letzte Zeile "Österreich"</td></tr>
            <tr><td>charset</td><td>Nicht zulässige Zeichen erkannt.</td><td>Emoji in Adresszeile</td></tr>
            <tr><td>charset_odd</td><td>Ungewöhnliche ASCII-Zeichen erkannt.</td><td>"Max % Muster"</td></tr>
            <tr><td>empty</td><td>Datensatz leer oder unlesbar.</td><td>Leerer Block</td></tr>
          </tbody>
        </table>
      </div>
    </article>

    <article class="rule-card">
      <h3>Namenscodes</h3>
      <div class="rule-table-wrap">
        <table class="rule-table">
          <thead>
            <tr><th>Code</th><th>Bedeutung</th><th>Beispiel</th></tr>
          </thead>
          <tbody>
            <tr><td>name_trim</td><td>Leerzeichen am Rand entfernt.</td><td>" Mcdonalds "</td></tr>
            <tr><td>name_hyphen_char</td><td>Trennzeichen zu Bindestrich vereinheitlicht.</td><td>"Heini _ Meier"</td></tr>
            <tr><td>name_hyphen_spacing</td><td>Leerzeichen um Bindestrich entfernt.</td><td>"Jean - Luc"</td></tr>
            <tr><td>name_case</td><td>Ungewöhnliche Groß-/Kleinschreibung korrigiert.</td><td>"MCDONALDS" -> "McDonalds"</td></tr>
            <tr><td>name_umlaut_typo</td><td>Möglicher Umlaut-Tippfehler.</td><td>"Müeller" (Hinweis)</td></tr>
            <tr><td>name_length</td><td>Länge außerhalb 1..255 Zeichen.</td><td>Mehr als 255 Zeichen</td></tr>
            <tr><td>name_blocked_chars</td><td>Ziffern/Code-Symbole im Namen.</td><td>"Max_1"</td></tr>
            <tr><td>name_format</td><td>Weicht vom Unicode-Namensmuster ab.</td><td>Nicht-Buchstaben außerhalb Trennern</td></tr>
          </tbody>
        </table>
      </div>
    </article>
  </section>
</main>

<footer>
  <p>Diese Seite beschreibt das aktuell implementierte Verhalten aus Validator und API. Für technische Details und Codes siehe README/HANDOVER.</p>
</footer>
</body>
</html>
