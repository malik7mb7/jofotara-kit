<?php

// Removes the saved settings (they hold the secret key).
// The invoice counter and the order records stay: they are part of the shop's tax history.

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('jofotara_kit_settings');
