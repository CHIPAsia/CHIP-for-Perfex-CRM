<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Version_103 extends App_module_migration
{
    public function up()
    {
        // Refresh the webhook controller copy created on activation, otherwise
        // existing installations keep serving the stale copied controller after
        // upgrading the module.
        $source = APP_MODULES_PATH . '/chip/controllers/Chip.php';
        $destination = APPPATH . '/controllers/gateways/Chip.php';

        if (!is_file($source) || !is_readable($source) || !file_exists($destination)) {
            return;
        }

        if (md5_file($source) === md5_file($destination)) {
            return;
        }

        $directory = dirname($destination);
        if (!is_writable($directory)) {
            return;
        }

        $temporary = $destination . '.tmp.' . getmypid();
        if (@copy($source, $temporary) && @rename($temporary, $destination)) {
            return;
        }

        if (file_exists($temporary)) {
            @unlink($temporary);
        }
    }
}
