#!/usr/bin/env bash
# Installs the exported package (in ./package) in a new application (./app), then uses it.
# Used by .github/workflows/install.yml.
set -euo pipefail
mkdir app
test ! -e package/tests
cd app
version=$(sed -n 's/.*"release": "v\(.*\)".*/\1/p' ../package/native.json)
cat > composer.json <<J
{
    "repositories": [{"type": "path", "url": "../package", "options": {"symlink": false, "versions": {"pqc-agility/pqc-agility": "$version"}}}, {"packagist.org": false}],
    "require": {"pqc-agility/pqc-agility": "^0.1@beta"},
    "scripts": {"post-install-cmd": "pqca-install", "post-update-cmd": "pqca-install"}
}
J
composer update --no-interaction --no-progress
cat > use.php <<'P'
<?php
require 'vendor/autoload.php';
$native = json_decode(file_get_contents('vendor/pqc-agility/pqc-agility/native.json'), true);
echo PHP_OS_FAMILY, ' ', php_uname('m'), ' PHP ', PHP_VERSION, ', library ', PqcAgility\Library::version(), "\n";
$core = new PqcAgility\Core(['config_version' => 1, 'profile' => 'development']);
$k = $core->generateKey('X25519MLKEM768');
$e = $core->kemEncapsulate('X25519MLKEM768', $k['public']);
$same = $core->kemDecapsulate('X25519MLKEM768', $k['secret'], $e['ciphertext']) === $e['shared_secret'];
exit($same && str_contains(PqcAgility\Library::version(), substr($native['release'], 1)) ? 0 : 1);
P
php use.php
