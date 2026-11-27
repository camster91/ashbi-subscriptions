<?php
/**
 * PHPUnit bootstrap: no WordPress, just our classes.
 *
 * @package AshbiSubscriptions
 */

// Unit tests run without WordPress; the plugin's direct-access guard only needs ABSPATH.
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
