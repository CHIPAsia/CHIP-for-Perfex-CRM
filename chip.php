<?php

/*
Module Name: CHIP for PerfexCRM
Description: Integrate CHIP with PerfexCRM
Version: 1.0.3
Requires at least: 2.3.*
*/

/**
 * Ensures that the module init file can't be accessed directly, only within the application.
 */
defined('BASEPATH') or exit('No direct script access allowed');

define('CHIP_MODULE_NAME', 'chip');

register_payment_gateway('chip_gateway', CHIP_MODULE_NAME);

/**
 * Register activation module hook
 */
register_activation_hook(CHIP_MODULE_NAME, 'chip_module_activation_hook');

register_activation_hook(CHIP_MODULE_NAME, 'chip_inject_controller');

hooks()->add_filter('module_chip_action_links', 'module_chip_action_links');

function chip_module_activation_hook()
{
  $CI = &get_instance();
  require_once(__DIR__ . '/install.php');
}

/**
 * Refresh the copied controller whenever an already-installed copy exists.
 *
 * The gateway's webhook URL points at application/controllers/gateways/Chip.php
 * whenever that file exists. Uploading a new module version does not reactivate
 * the module, so without this synchronization step the copied controller would
 * keep serving the previously shipped code (and its old authorization checks).
 */
if (defined('APPPATH') && defined('APP_MODULES_PATH') && file_exists(APPPATH . '/controllers/gateways/Chip.php')) {
  chip_sync_controller();
}

function chip_sync_controller()
{
  $source      = APP_MODULES_PATH . '/chip/controllers/Chip.php';
  $destination = APPPATH . '/controllers/gateways/Chip.php';

  if (!is_file($source) || !is_readable($source)) {
    return false;
  }

  if (is_file($destination) && md5_file($source) === md5_file($destination)) {
    return true;
  }

  $directory = dirname($destination);
  if (!is_dir($directory) && !@mkdir($directory, 0755, true)) {
    return false;
  }

  // Write to a temporary file and rename so a concurrent request never reads a
  // half-written controller.
  $temporary = $destination . '.tmp.' . getmypid();
  if (!@copy($source, $temporary)) {
    return false;
  }

  if (!@rename($temporary, $destination)) {
    @unlink($temporary);
    return false;
  }

  return true;
}

function chip_inject_controller()
{
  chip_sync_controller();
}

function module_chip_action_links($actions)
{
  $actions[] = '<a href="' . admin_url('settings?group=payment_gateways#online_payments_chip_tab') . '">' . _l('settings') . '</a>';

  return $actions;
}
