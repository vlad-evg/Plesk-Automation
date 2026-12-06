<?php

declare(strict_types=1);

/**
 * First page of the extension. For now it only proves the pieces fit: the shared core loads inside the panel
 * and the guard hands each user their own domains.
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
        $guard = Modules_Sslplugin_Guard::forSession();
        $rows  = [];
        foreach ($guard->domains() as $id => $domain) {
            $rows[] = ['id' => $id, 'name' => $domain->getDisplayName(), 'hosting' => $domain->hasHosting()];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $this->view->domains     = $rows;
        $this->view->isAdmin     = $guard->isAdmin();
        $this->view->version     = Modules_Sslplugin_Core::version();
        $this->view->coreVersion = Modules_Sslplugin_Core::coreVersion();
    }
}
