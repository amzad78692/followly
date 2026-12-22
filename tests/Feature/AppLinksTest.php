<?php

it('serves the Apple app site association once the team ID is set', function () {
    config(['mobile.app_links.ios_team_id' => null]);
    $this->get('/.well-known/apple-app-site-association')->assertNotFound();

    config(['mobile.app_links.ios_team_id' => 'TEAM123']);

    $this->get('/.well-known/apple-app-site-association')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson([
            'applinks' => [
                'details' => [[
                    'appIDs' => ['TEAM123.com.followly.app'],
                    'components' => [
                        ['/' => '/influencers/add', 'exclude' => true],
                        ['/' => '/influencers/*'],
                        ['/' => '/c/*'],
                        ['/' => '/f/*'],
                        ['/' => '/u/*'],
                    ],
                ]],
            ],
        ]);
});

it('serves Android asset links once a signing fingerprint is set', function () {
    config(['mobile.app_links.android_sha256' => []]);
    $this->get('/.well-known/assetlinks.json')->assertNotFound();

    config(['mobile.app_links.android_sha256' => ['AA:BB']]);

    $this->get('/.well-known/assetlinks.json')
        ->assertOk()
        ->assertExactJson([[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => 'com.followly.app',
                'sha256_cert_fingerprints' => ['AA:BB'],
            ],
        ]]);
});
