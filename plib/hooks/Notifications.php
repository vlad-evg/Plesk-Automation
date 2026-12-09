<?php

declare(strict_types=1);

/** The messages this extension may put into Plesk's notification list. */
class Modules_Sslplugin_Notifications extends pm_Hook_Notifications
{
    public function getNotifications()
    {
        return [
            Modules_Sslplugin_Notice_Alert::ID => new Modules_Sslplugin_Notice_Alert(),
        ];
    }
}
