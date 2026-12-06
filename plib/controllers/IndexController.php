<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\View\View;
use SslPlugin\Web\App;
use SslPlugin\Web\FormGuard;

/**
 * The customer pages. This controller only connects the parts and hands the result to Plesk's frame; what
 * happens is decided in the shared SslPlugin\Web\App, the same code the cPanel plugin shows.
 * Nothing here names the seller: the customer side is white-label.
 */
class IndexController extends pm_Controller_Action
{
    /** customers and resellers use the extension too, not only the administrator */
    protected $_accessLevel = ['admin', 'reseller', 'client'];

    public function init()
    {
        parent::init();
        Modules_Sslplugin_Core::boot();
        $this->view->pageTitle = 'SSL Certificates';
    }

    public function indexAction()
    {
        $config = Modules_Sslplugin_Core::config();
        $self   = pm_Context::getActionUrl('index', 'index');
        $client = pm_Session::getClient();
        $guard  = new FormGuard(Modules_Sslplugin_Core::sessionSecret(), 'plesk-' . (int)$client->getId());
        $view   = new View(Modules_Sslplugin_Core::dir() . '/templates', ['self' => $self, 'guard' => $guard]);

        try {
            $limits = new Modules_Sslplugin_Guard($client);
            if (!$limits->allowed()) {
                // the hosting plan does not include the extension (or there is no website in it yet)
                $this->show($view->render('cpanel/problem', ['title' => 'Not available', 'text' => 'SSL certificates are not part of your hosting plan, or there is no website in it yet.', 'code' => 'PLAN']), $config);

                return;
            }
            $request = $this->getRequest();
            $app     = new App(
                new AccountStore(Modules_Sslplugin_Core::ownerFolder((int)$client->getId()), ServerId::current()),
                new Client(new CurlTransport(), $config->environment()),
                $config,
                $guard,
                $view,
                new Modules_Sslplugin_Panel($limits, (string)$client->getProperty('email')),
                \SslPlugin\Panel\WebLook::fetch(...),
            );
            $content = $app->handle($request->isPost() ? 'POST' : 'GET', $request->getQuery(), $request->getPost());
        } catch (Throwable $e) {
            // never a blank page or a PHP error for the customer; the detail goes to Plesk's log
            pm_Log::err('sslplugin: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $content = $view->render('cpanel/problem', ['title' => 'Something went wrong', 'text' => 'The page could not be shown.', 'code' => 'PAGE']);
        }

        $this->show($content, $config);
    }

    private function show(string $content, Config $config): void
    {
        $css = rtrim(pm_Context::getHtdocsDir(), '/') . '/assets/sslplugin.css';
        $this->view->content    = $content;
        $this->view->stylesheet = pm_Context::getBaseUrl() . 'assets/sslplugin.css?v=' . rawurlencode(Modules_Sslplugin_Core::version() . '-' . (string)(@filemtime($css) ?: 0));
        $this->view->accent     = $config->accentColour();
        $this->view->brand      = $config->brandName();
        // the administrator gets a way back to the server-wide pages
        $this->view->adminUrl   = pm_Session::getClient()->isAdmin() ? pm_Context::getActionUrl('admin', 'index') : '';
    }
}
