<?php

/**
 * Plugin Name:       Wash Window App
 * Plugin URI:        https://hiiinc.net
 * Description:       Custom Jobber API Integration.
 * Version:           1.0.0
 * Author:            Djofil Demerin
 * Author URI:        https://hiiinc.net
 */

if (!defined('ABSPATH')) exit;

require __DIR__ . '/vendor/autoload.php';

use WashWindowApp\WakeUp;

new WakeUp();
