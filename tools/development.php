<?php

declare(strict_types=1);

// Development-only root with the actual reviewed Lock checkout, not a fake tag.
$root = dirname(__DIR__);
$manifest = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$manifest['require']['componenta/lock'] = 'dev-main#066640622ee2e6ff654a8a63956c4af46bdd8613';
$manifest['repositories'] = [['type' => 'vcs', 'url' => 'https://github.com/componenta/lock.git']];
$manifest['minimum-stability'] = 'stable';
$manifest['prefer-stable'] = true;
if (file_put_contents($root . '/composer.dev.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
    throw new RuntimeException('Cannot write development manifest.');
}
