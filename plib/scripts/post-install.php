<?php

declare(strict_types=1);

/**
 * Runs after every install and every update of the extension: puts the unattended run into Plesk's scheduler
 * (once; an update replaces the entry).
 */
pm_Context::init('sslautomation');

try {
    Modules_Sslautomation_Job::schedule();
} catch (Throwable $e) {
    echo 'The scheduled task could not be created: ' . $e->getMessage() . "\n";
    exit(1);
}
