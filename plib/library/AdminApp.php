<?php

declare(strict_types=1);

use SslPlugin\Branding\Logo;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Whm\Overview;
use SslPlugin\Whm\Settings;

/**
 * The administrator's side: turns a request into the HTML of the content area.
 *
 *   ?page=           every customer's certificates (POST do=run starts a background run now)
 *   ?page=settings   test mode, branding (name, logo, colour), links, validation and e-mail alerts (POST saves)
 *   ?page=log        what the background job did lately
 *
 * The numbers and the checks of the settings are the shared ones the cPanel plugin uses in WHM
 * (SslPlugin\Whm\Overview, SslPlugin\Whm\Settings); only the wording of the pages is Plesk's own.
 * Nothing in this class calls Plesk: what it needs from the panel is handed in.
 */
final class Modules_Sslplugin_AdminApp
{
    /**
     * @param \Closure():bool        $startRun  starts a background run, true when it was started
     * @param \Closure(string):string $ownerName the name to show for an entry of the overview file
     */
    public function __construct(
        private readonly FormGuard $guard,
        private readonly View $view,
        private readonly \Closure $startRun,
        private readonly \Closure $ownerName,
        private readonly bool $scheduled,
        private readonly string $settingsFile,
        private readonly string $indexFile,
        private readonly string $logFile,
        private readonly string $version,
    ) {
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads uploaded files by field name, already read
     */
    public function handle(string $method, array $query, array $post, array $uploads = []): string
    {
        return match ($query['page'] ?? '') {
            'settings' => $this->settings($method, $post, $uploads),
            'log'      => $this->view->render('plesk/log', ['lines' => Modules_Sslplugin_Log::tail(200, $this->logFile), 'version' => $this->version]),
            default    => $this->overview($method, $post),
        };
    }

    /** @param array<string,mixed> $post */
    private function overview(string $method, array $post): string
    {
        $flash = null;
        if (strtoupper($method) === 'POST') {
            if (($post['do'] ?? '') === 'run' && $this->guard->accepts('run', $method, $post)) {
                $flash = ($this->startRun)()
                    ? ['tone' => 'success', 'title' => 'A run was started', 'text' => 'Every customer is checked now. Reload this page in a minute to see the result.']
                    : ['tone' => 'danger', 'title' => 'The run could not be started', 'text' => 'The next scheduled run will do the same within ten minutes.'];
            } else {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            }
        }
        $overview = Overview::load($this->indexFile);
        $names    = [];
        $rows     = [];
        foreach ($overview->rows as $row) {
            $names[$row['account']] ??= ($this->ownerName)((string)$row['account']);
            $rows[] = ['owner' => $names[$row['account']]] + $row;
        }

        return $this->view->render('plesk/overview', [
            'flash'     => $flash,
            'rows'      => $rows,
            'counts'    => $overview->counts,
            'writtenAt' => $overview->writtenAt,
            'scheduled' => $this->scheduled,
            'sandbox'   => Settings::current($this->settingsFile)['environment'] === 'sandbox',
            'version'   => $this->version,
        ]);
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads
     */
    private function settings(string $method, array $post, array $uploads = []): string
    {
        $dir   = dirname($this->settingsFile);
        $saved = Settings::current($this->settingsFile);
        $state = ['values' => $saved, 'errors' => [], 'flash' => null, 'version' => $this->version, 'logoUri' => Logo::dataUri($dir, $saved['logo'])];
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('plesk/settings', $state);
        }
        if (!$this->guard->accepts('settings', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'Nothing was saved', 'text' => 'The page was open for too long. Please check the form and save again.'];

            return $this->view->render('plesk/settings', $state);
        }

        $checked = Settings::fromForm($post);
        // the logo: kept as it is, taken away, or replaced by an uploaded picture that passed the check
        $checked['values']['logo'] = isset($post['logo_remove']) ? '' : $saved['logo'];
        $picture = null;
        $upload  = $uploads['logo'] ?? null;
        if (is_array($upload) && (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ((int)$upload['error'] !== UPLOAD_ERR_OK) {
                $checked['errors']['logo'] = 'The picture did not arrive (it may be larger than 1 MB). Please try again.';
            } else {
                try {
                    $picture = Logo::prepare((string)($upload['bytes'] ?? ''));
                } catch (\InvalidArgumentException $e) {
                    $checked['errors']['logo'] = $e->getMessage();
                }
            }
        }
        $state['values'] = $checked['values'];
        $state['errors'] = $checked['errors'];
        if ($checked['errors'] !== []) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'Nothing was saved.'];

            return $this->view->render('plesk/settings', $state);
        }
        if ($picture !== null) {
            $name = Logo::store($picture['bytes'], $picture['extension'], $dir);
            if ($name === '') {
                $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The logo could not be written.'];

                return $this->view->render('plesk/settings', $state);
            }
            $checked['values']['logo'] = $state['values']['logo'] = $name;
        }
        if (!Settings::save($checked['values'], $this->settingsFile)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The settings file could not be written.'];
        } else {
            // the shared code makes the file world-readable for cPanel; here only Plesk reads it
            @chmod($this->settingsFile, 0600);
            Logo::clean($dir, $checked['values']['logo']);
            $state['logoUri'] = Logo::dataUri($dir, $checked['values']['logo']);
            $state['flash'] = ['tone' => 'success', 'title' => 'Settings saved', 'text' => 'They apply to every customer from the next page view.'];
        }

        return $this->view->render('plesk/settings', $state);
    }
}
