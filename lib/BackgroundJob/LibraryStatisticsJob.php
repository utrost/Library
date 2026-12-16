<?php

declare(strict_types=1);

namespace OCA\Library\BackgroundJob;

use OCA\Library\Service\LibraryStatisticsSnapshot;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\IUserManager;

final class LibraryStatisticsJob extends QueuedJob {
    public function __construct(ITimeFactory $time, private LibraryStatisticsSnapshot $statistics, private IUserManager $users) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        $uid = $argument['uid'] ?? '';
        if (is_string($uid) && $uid !== '' && $this->users->userExists($uid)) $this->statistics->refresh($uid);
    }
}
