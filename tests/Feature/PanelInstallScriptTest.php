<?php

test('the panel installer is served at a short address', function () {
    $script = $this->get('/panel.sh')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();

    expect($script)->toBe(file_get_contents(base_path('docker/self-hosted/install.sh')))
        ->toStartWith("#!/usr/bin/env bash\n")
        ->toContain('curl -fsSL https://serveros.com/panel.sh | sudo bash');
});

test('the panel installer asks for what it was not given, even when piped', function () {
    $script = $this->get('/panel.sh')->assertOk()->getContent();

    expect($script)->toContain('read -r -p "$2 " answer < /dev/tty')
        ->toContain('ask DOMAIN')
        ->toContain('ask EMAIL');
});

test('the panel installer is a different script from the one that connects a machine', function () {
    expect($this->get('/panel.sh')->assertOk()->getContent())
        ->not->toBe($this->get('/install.sh')->assertOk()->getContent());
});
