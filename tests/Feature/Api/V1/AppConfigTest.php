<?php

it('works without signing in', function () {
    $this->getJson('/api/v1/app/config')
        ->assertOk()
        ->assertJsonStructure(['data' => ['versions' => ['android' => ['minimum', 'latest'], 'ios'], 'features', 'locales', 'per_page', 'links' => ['privacy', 'terms', 'data_deletion']]])
        ->assertJsonPath('data.update', null);
});

it('tells an old app it must update', function () {
    config(['mobile.versions.android.minimum' => '1.2.0', 'mobile.versions.android.latest' => '1.3.0']);

    $this->getJson('/api/v1/app/config?platform=android&version=1.1.9')
        ->assertJsonPath('data.update.required', true)
        ->assertJsonPath('data.update.available', true);
});

it('tells an app between minimum and latest an update is available', function () {
    config(['mobile.versions.ios.minimum' => '1.0.0', 'mobile.versions.ios.latest' => '1.3.0']);

    $this->getJson('/api/v1/app/config?platform=ios&version=1.2.0')
        ->assertJsonPath('data.update.required', false)
        ->assertJsonPath('data.update.available', true);
});

it('tells the latest app nothing is needed', function () {
    config(['mobile.versions.ios.minimum' => '1.0.0', 'mobile.versions.ios.latest' => '1.0.0']);

    $this->getJson('/api/v1/app/config?platform=ios&version=1.0.0')
        ->assertJsonPath('data.update.required', false)
        ->assertJsonPath('data.update.available', false);
});

it('rejects a malformed version', function () {
    $this->getJson('/api/v1/app/config?platform=ios&version=latest')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed');
});
