<?php
declare(strict_types=1);

namespace OCA\Library\Service;

use OCP\IConfig;
use OCP\Security\ICredentialsManager;

final class PersonalProviderKeys {
    private const SETTINGS = [
        'google-books' => ['library-googlebooks', 'google_books_lookup_enabled', 256],
        'comic-vine' => ['library-comicvine', 'comicvine_enabled', 128],
    ];

    public function __construct(private IConfig $config, private ICredentialsManager $credentials) {}

    public function enabled(string $provider): bool {
        return $this->config->getAppValue('library', self::SETTINGS[$provider][1], 'no') === 'yes';
    }

    public function get(string $provider, string $uid): ?string {
        if ($uid === '') return null;
        $key = $this->credentials->retrieve($uid, self::SETTINGS[$provider][0]);
        return is_string($key) && $key !== '' ? $key : null;
    }

    public function change(string $provider, string $uid, #[\SensitiveParameter] string $key, bool $remove): void {
        if ($uid === '' || !isset(self::SETTINGS[$provider])) throw new \InvalidArgumentException('invalid');
        [$identifier, , $limit] = self::SETTINGS[$provider];
        if ($remove) {
            $this->credentials->delete($uid, $identifier);
        } elseif ($this->enabled($provider) && strlen($key) <= $limit && preg_match('/\A[A-Za-z0-9_-]+\z/', $key)) {
            $this->credentials->store($uid, $identifier, $key);
        } else {
            throw new \InvalidArgumentException('invalid');
        }
    }
}
