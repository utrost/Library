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
    public const OPDS = 'opds';

    public function __construct(private IDBConnection $db, private IUserManager $users, private IProvider $tokens) {}

    public function devices(string $uid): array {
        $r = $this->db->executeQuery('SELECT login,slot,adapter,label,created_at,last_used FROM *PREFIX*library_read_devices '
            . 'WHERE user_id=? ORDER BY created_at DESC,login', [$uid]);
        try { return $r->fetchAll(); } finally { $r->closeCursor(); }
    }

    public function create(string $uid, string $label, string $adapter, #[\SensitiveParameter] string $appPassword): array {
        $label = trim($label);
        if ($adapter !== self::OPDS || $label === '' || mb_strlen($label) > 80 || preg_match('/[\p{C}]/u', $label)) {
            throw new \InvalidArgumentException();
        }
        $token = $this->appToken($uid, $appPassword);
        if ($token === null) throw new \InvalidArgumentException();
        $login = $this->tokenLogin($token);
        $devices = $this->devices($uid);
        if (in_array($login,array_column($devices,'login'),true)) throw new \DomainException();
        $used = array_map('intval', array_column($devices, 'slot'));
        $row = ['login' => $login, 'user_id' => $uid, 'adapter' => $adapter, 'label' => $label,
            'created_at' => time(), 'last_used' => 0, 'verifier' => ''];
        for ($slot = 1; $slot <= self::LIMIT; $slot++) {
            if (in_array($slot, $used, true)) continue;
            if ($this->db->insertIgnoreConflict('library_read_devices', $row + ['slot' => $slot]) === 1) {
                return ['login' => $login];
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

    private function tokenLogin(IToken $token): string {
        return 'nc-' . substr(hash('sha256', $token->getUID() . ':' . $token->getId()), 0, 32);
    }

    public function opds(string $uid, #[\SensitiveParameter] string $secret): ?array {
        if ($uid === '' || !$this->users->get($uid)?->isEnabled()) return null;
        $token = $this->appToken($uid, $secret);
        if ($token === null) return null;
        $r = $this->db->executeQuery('SELECT user_id,login,adapter,label,last_used FROM *PREFIX*library_read_devices '
            . 'WHERE user_id=? AND login=? AND adapter=?', [$uid,$this->tokenLogin($token),self::OPDS]);
        try { return $r->fetch() ?: null; } finally { $r->closeCursor(); }
    }

    public function used(array $device): void {
        $now = time();
        if ($now - (int)$device['last_used'] < 60) return;
        $this->db->executeStatement('UPDATE *PREFIX*library_read_devices SET last_used=? WHERE login=? AND last_used<?',
            [$now, $device['login'], $now - 59]);
    }

    public function revoke(string $uid, string $login): void {
        $this->db->executeStatement('DELETE FROM *PREFIX*library_read_devices WHERE user_id=? AND login=?', [$uid, $login]);
    }

    public function deleteUser(string $uid): void {
        $this->db->executeStatement('DELETE FROM *PREFIX*library_read_devices WHERE user_id=?', [$uid]);
    }
}
