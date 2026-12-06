<?php

declare(strict_types=1);

use SslPlugin\Alert\Alerts;
use SslPlugin\Alert\SendmailMailer;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Reissuer;
use SslPlugin\Panel\WebLook;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Worker\AccountJob;
use SslPlugin\Worker\Index;

/**
 * The unattended run: moves every certificate on this server one step on without anyone opening a page
 * (validation, install, replacement before the end). What happens to a certificate is decided in the shared
 * SslPlugin\Worker\AccountJob, the same code the cPanel plugin runs; this class only goes from one Plesk user
 * to the next and gives each run a panel that is limited to that user.
 *
 * Plesk runs the task as its own user for everybody, so the limit is the guard: each owner's run gets a guard
 * built for that owner and nothing else. The plan permission is not asked here: it decides who may use the
 * pages, and a certificate that is already there is kept alive either way.
 */
final class Modules_Sslplugin_Job
{
    /** a run stops starting new owners after this many seconds; those left go first on the next run */
    public const BUDGET = 420;

    private const MARK = 'job.ran';

    /**
     * Plesk users that have a certificate list here, the one waiting longest first.
     *
     * @return int[]
     */
    public static function owners(): array
    {
        $base = rtrim(pm_Context::getVarDir(), '/') . '/owners';
        $list = [];
        foreach (is_dir($base) ? (array)scandir($base) : [] as $name) {
            if (!is_string($name) || preg_match('/^[1-9][0-9]{0,9}$/', $name) !== 1 || !is_dir($base . '/' . $name . '/' . AccountStore::DIR_NAME)) {
                continue;
            }
            $list[(int)$name] = (int)@filemtime($base . '/' . $name . '/' . AccountStore::DIR_NAME . '/' . self::MARK);
        }
        asort($list);

        return array_keys($list);
    }

    /**
     * One owner's run.
     *
     * @return array{ran:bool,certificates:array<int,array<string,mixed>>}
     */
    public static function runFor(pm_Client $client): array
    {
        $config = Modules_Sslplugin_Core::config();
        $store  = new AccountStore(Modules_Sslplugin_Core::ownerFolder((int)$client->getId()), ServerId::current());
        $panel  = new Modules_Sslplugin_Panel(new Modules_Sslplugin_Guard($client, false), (string)$client->getProperty('email'));
        $api    = new Client(new CurlTransport(), $config->environment());
        $label  = $config->brandName() !== '' ? $config->brandName() : 'SSL plugin';
        $keys   = $panel->keys($label);
        $sites  = $panel->domains();
        $job    = new AccountJob(
            $store,
            $api,
            new Enroller($api, $store, $keys),
            new Prover($api, $store, $sites, $panel->proofFiles(), $panel->proofZones(), WebLook::fetch(...)),
            new Installer($api, $store, $panel->keys(), $sites, $panel->sites()),
            $keys,
            new Reissuer($api, $store, $keys),
            new Alerts($store, new SendmailMailer($config->brandName()), static fn (): string => $sites->contactEmail(), $config),
        );

        try {
            return $job->run();
        } finally {
            @touch($store->directory() . '/' . self::MARK);
        }
    }

    /**
     * Every owner, one after the other. One owner failing never stops the others; only one run at a time.
     *
     * @return array{started:bool,owners:int,ran:int,failed:int,gone:int,left:int,seconds:int}
     */
    public static function runAll(int $budget = self::BUDGET): array
    {
        $var    = rtrim(pm_Context::getVarDir(), '/');
        $result = ['started' => false, 'owners' => 0, 'ran' => 0, 'failed' => 0, 'gone' => 0, 'left' => 0, 'seconds' => 0];
        $lock   = @fopen($var . '/job.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $result; // the previous run is still going
        }
        $start  = time();
        $owners = self::owners();
        $index  = [];
        $result = ['started' => true, 'owners' => count($owners)] + $result;
        try {
            foreach ($owners as $position => $id) {
                if (time() - $start >= $budget) {
                    $result['left'] = count($owners) - $position;
                    break;
                }
                try {
                    $client = pm_Client::getByClientId($id);
                } catch (Throwable $e) {
                    $result['gone']++; // the Plesk user was removed; the list is left alone, nothing runs for it

                    continue;
                }
                try {
                    $report = self::runFor($client);
                    $result['ran'] += $report['ran'] ? 1 : 0;
                    $index[(string)$client->getProperty('login')] = Index::clean($report);
                } catch (Throwable $e) {
                    $result['failed']++;
                    pm_Log::err('sslplugin job, user ' . $id . ': ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
                }
            }
            if ($result['left'] === 0) {
                // the overview for the provider's own pages; only written by a run that reached everybody
                Index::write($index, $var . '/index.json');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $result['seconds'] = time() - $start;

        return $result;
    }

    /** The task in Plesk's scheduler: every ten minutes, at minutes of its own so servers do not all call at once. */
    public static function schedule(): void
    {
        self::unschedule();
        $first = random_int(0, 9);
        $task  = new pm_Scheduler_Task();
        $task->setSchedule([
            'minute' => implode(',', array_map(static fn (int $n): int => $first + 10 * $n, range(0, 5))),
            'hour'   => '*',
            'dom'    => '*',
            'month'  => '*',
            'dow'    => '*',
        ]);
        $task->setCmd('job.php');
        pm_Scheduler::getInstance()->putTask($task);
    }

    public static function unschedule(): void
    {
        $scheduler = pm_Scheduler::getInstance();
        foreach ($scheduler->listTasks() as $task) {
            $scheduler->removeTask($task);
        }
    }
}
