<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IProvider;
use OCP\Authentication\Token\IToken;
use OCP\IDBConnection;
use OCP\IUserManager;

/** Dedicated high-entropy device credentials. The account password is never used. */
final class ReaderConnections {
    private const LIMIT = 24;
    public const RUSTREADER = 'rustreader';
    public const QUOTATIONS = 'rustreader-notes';
    public const OPDS = 'opds';
    public const KOREADER = 'koreader';

    public function __construct(private IDBConnection $db, private IUserManager $users, private IProvider $tokens) {}

    public function devices(string $uid): array {
        $r = $this->db->executeQuery('SELECT login,slot,adapter,label,created_at,last_used,last_sync FROM *PREFIX*library_read_devices '
            . 'WHERE user_id=? ORDER BY created_at DESC,login', [$uid]);
        try { return $r->fetchAll(); } finally { $r->closeCursor(); }
    }

    public function deviceStatus(string $uid, string $login): ?array {
        if (strlen($login)>36) return null;
        $r = $this->db->executeQuery('SELECT adapter,last_used,last_sync FROM *PREFIX*library_read_devices '
            . 'WHERE user_id=? AND login=?', [$uid,$login]);
        try { $row=$r->fetch(); } finally { $r->closeCursor(); }
        if (!$row) return null;
        return ['adapter'=>$row['adapter'], 'lastRequest'=>(int)$row['last_used'],
            'lastSync'=>$row['last_sync']===null ? null : (int)$row['last_sync'], 'checkedAt'=>time()];
    }

    public function create(string $uid, string $label, string $adapter, #[\SensitiveParameter] string $appPassword): array {
        $label = trim($label);
        if (!in_array($adapter,[self::OPDS,self::KOREADER,self::RUSTREADER,self::QUOTATIONS],true) || $label === '' || mb_strlen($label) > 80 || preg_match('/[\p{C}]/u', $label)) {
            throw new \InvalidArgumentException();
        }
        $verifier = '';
        $secret = null;
        if ($adapter !== self::KOREADER) {
            $token = $this->appToken($uid, $appPassword);
            if ($token === null) throw new \InvalidArgumentException();
            $login = $this->tokenLogin($token,$adapter);
        } else {
            // KOReader sends an MD5-derived key. Generate a dedicated, high-entropy
            // password and store only a one-way verifier of that protocol key.
            $login = 'ko-' . bin2hex(random_bytes(16));
            $secret = bin2hex(random_bytes(24));
            $verifier = $this->koVerifier($login,md5($secret));
        }
        $devices = $this->devices($uid);
        if (in_array($login,array_column($devices,'login'),true)) throw new \DomainException();
        $used = array_map('intval', array_column($devices, 'slot'));
        $row = ['login' => $login, 'user_id' => $uid, 'adapter' => $adapter, 'label' => $label,
            'created_at' => time(), 'last_used' => 0, 'verifier' => $verifier];
        for ($slot = 1; $slot <= self::LIMIT; $slot++) {
            if (in_array($slot, $used, true)) continue;
            if ($this->db->insertIgnoreConflict('library_read_devices', $row + ['slot' => $slot]) === 1) {
                return $secret === null ? ['login'=>$login] : ['login'=>$login,'password'=>$secret];
            }
        }
        throw new \OverflowException();
    }

    private function appToken(string $uid, #[\SensitiveParameter] string $secret): ?IToken {
        if ($secret === '' || strlen($secret) > 256) return null;
        try { $token = $this->tokens->getToken($secret); }
        catch (InvalidTokenException) { return null; }
        return $token->getType() === IToken::PERMANENT_TOKEN && $token->getUID() === $uid
            && ($token->getScopeAsArray()[IToken::SCOPE_FILESYSTEM] ?? false) ? $token : null;
    }

    private function tokenLogin(IToken $token,string $adapter): string {
        return (match ($adapter) { self::RUSTREADER => 'rr-', self::QUOTATIONS => 'rn-', default => 'nc-' }) . substr(hash('sha256', $token->getUID() . ':' . $token->getId()), 0, 32);
    }

    public function opds(string $uid, #[\SensitiveParameter] string $secret): ?array {
        return $this->registered($uid,$secret,self::OPDS);
    }

    public function rustreader(string $uid, #[\SensitiveParameter] string $secret): ?array {
        return $this->registered($uid,$secret,self::RUSTREADER);
    }

    public function quotations(string $uid, #[\SensitiveParameter] string $secret): ?array {
        return $this->registered($uid,$secret,self::QUOTATIONS);
    }

    private function registered(string $uid, #[\SensitiveParameter] string $secret,string $adapter): ?array {
        if ($uid === '' || !$this->users->get($uid)?->isEnabled()) return null;
        $token = $this->appToken($uid, $secret);
        if ($token === null) return null;
        $r = $this->db->executeQuery('SELECT user_id,login,adapter,label,last_used FROM *PREFIX*library_read_devices '
            . 'WHERE user_id=? AND login=? AND adapter=?', [$uid,$this->tokenLogin($token,$adapter),$adapter]);
        try { return $r->fetch() ?: null; } finally { $r->closeCursor(); }
    }

    private function koVerifier(string $login, #[\SensitiveParameter] string $key): string {
        return hash('sha256', 'library-koreader:' . $login . ':' . $key);
    }

    public function koreader(string $login, #[\SensitiveParameter] string $key): ?array {
        if (!preg_match('/^ko-[0-9a-f]{32}$/D',$login) || !preg_match('/^[0-9a-f]{32}$/D',$key)) return null;
        $r = $this->db->executeQuery('SELECT user_id,login,adapter,label,last_used,verifier FROM *PREFIX*library_read_devices WHERE login=? AND adapter=?',[$login,self::KOREADER]);
        try { $row=$r->fetch(); } finally { $r->closeCursor(); }
        $matches=hash_equals($row['verifier'] ?? str_repeat('0',64),$this->koVerifier($login,$key));
        if (!$matches || !$row || !$this->users->get($row['user_id'])?->isEnabled()) return null;
        unset($row['verifier']);
        return $row;
    }

    public function used(array $device): void {
        $now = time();
        if ($now - (int)$device['last_used'] < 60) return;
        $this->db->executeStatement('UPDATE *PREFIX*library_read_devices SET last_used=? WHERE login=? AND last_used<?',
            [$now, $device['login'], $now - 59]);
    }

    public function revoke(string $uid, string $login): void {
        $this->db->beginTransaction();
        try {
            $removed = $this->db->executeStatement('DELETE FROM *PREFIX*library_read_devices WHERE user_id=? AND login=?', [$uid, $login]);
            if ($removed) $this->db->executeStatement('DELETE FROM *PREFIX*library_read_observed WHERE login=?', [$login]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function deleteUser(string $uid): void {
        $this->db->executeStatement('DELETE FROM *PREFIX*library_read_observed WHERE login IN (SELECT login FROM *PREFIX*library_read_devices WHERE user_id=?)', [$uid]);
        $this->db->executeStatement('DELETE FROM *PREFIX*library_read_documents WHERE user_id=?', [$uid]);
        $this->db->executeStatement('DELETE FROM *PREFIX*library_read_devices WHERE user_id=?', [$uid]);
    }
}
