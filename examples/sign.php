<?php
require 'vendor/autoload.php';

use PqcAgility\Core;

$core = new Core(['config_version' => 1, 'profile' => 'development']);
$key = $core->generateKey('ML-DSA-65');
$signature = $core->sign('ML-DSA-65', $key['secret'], 'Hello');

var_dump($core->verify('ML-DSA-65', $key['public'], 'Hello', $signature));   // bool(true)
var_dump($core->verify('ML-DSA-65', $key['public'], 'Changed', $signature)); // bool(false)
