<?php
declare(strict_types=1);
namespace Dhs\Rest;

final class Outbox {
    public function __construct(private Store $store) {}
    public function deliver(callable $send, int $limit = 50): array {
        $result=['sent'=>0,'failed'=>0];
        $rows=$this->store->all('SELECT id FROM adapter_outbox WHERE sent_at IS NULL AND attempts < 10 AND (locked_until IS NULL OR locked_until < ?) ORDER BY created_at LIMIT '.max(1,min($limit,100)),[time()]);
        foreach ($rows as $row) {
            $lease=bin2hex(random_bytes(24));
            // SMTP timeout is 30s; a 5-minute lease prevents concurrent worker sends.
            if ($this->store->run('UPDATE adapter_outbox SET locked_until = ?, lock_token = ?, attempts = attempts + 1 WHERE id = ? AND sent_at IS NULL AND (locked_until IS NULL OR locked_until < ?)',[time()+300,$lease,$row['id'],time()])!==1) continue;
            $mail=$this->store->one('SELECT * FROM adapter_outbox WHERE id = ? AND lock_token = ?',[$row['id'],$lease]);
            try { $ok=$send($mail); } catch (\Throwable) { $ok=false; }
            if ($ok) {
                // Erase reset links/tokens from delivered outbox entries.
                $this->store->run("UPDATE adapter_outbox SET sent_at = ?, body = '', lock_token = NULL, locked_until = NULL WHERE id = ? AND lock_token = ?",[time(),$row['id'],$lease]);
                $result['sent']++;
            } else {
                $this->store->run('UPDATE adapter_outbox SET lock_token = NULL, locked_until = ? WHERE id = ? AND lock_token = ?',[time()+300,$row['id'],$lease]);
                $result['failed']++;
            }
        }
        return $result;
    }
}
