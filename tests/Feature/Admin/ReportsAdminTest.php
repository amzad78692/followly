<?php

use App\Filament\Resources\Collections\Pages\ManageCollections;
use App\Filament\Resources\Reports\Pages\ManageReports;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Admin;
use App\Models\Collection;
use App\Models\Report;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->admin = superAdmin();
    $this->actingAs($this->admin, 'admin');

    $this->reporter = User::factory()->create(['email' => 'reporter@example.com']);
    $this->sara = User::factory()->create(['name' => 'Sara', 'username' => 'sara', 'is_public' => true, 'bio' => 'Rude words']);
    $this->kitchen = Collection::create(['user_id' => $this->sara->id, 'name' => 'Kitchen', 'is_public' => true, 'share_token' => 'k']);
});

function reportOf($reportable, User $reporter, string $reason = 'spam'): Report
{
    return Report::create([
        'reporter_id' => $reporter->id,
        'reportable_type' => $reportable->getMorphClass(),
        'reportable_id' => $reportable->getKey(),
        'reason' => $reason,
    ]);
}

it('opens the reports page and lists pending reports', function () {
    $profile = reportOf($this->sara, $this->reporter, 'harassment');
    $collection = reportOf($this->kitchen, $this->reporter);
    $closed = tap(reportOf(User::factory()->create(['is_public' => true]), $this->reporter))->dismiss();

    $this->get('/admin/reports')->assertOk();

    Livewire::test(ManageReports::class)
        ->assertCanSeeTableRecords([$profile, $collection])
        ->assertCanNotSeeTableRecords([$closed])
        ->assertSee('@sara (Sara)')
        ->assertSee('Harassment or bullying')
        ->assertSee('reporter@example.com');
});

it('keeps admins without permissions out of the reports page', function () {
    $this->actingAs(Admin::factory()->create(['email' => 'no-role@example.com']), 'admin');

    $this->get('/admin/reports')->assertForbidden();
});

it('hides a reported collection and closes every open report of it', function () {
    $report = reportOf($this->kitchen, $this->reporter);
    $other = reportOf($this->kitchen, User::factory()->create());

    Livewire::test(ManageReports::class)
        ->callAction(TestAction::make('hideCollection')->table($report))
        ->assertHasNoActionErrors();

    expect($this->kitchen->refresh())->hidden_at->not->toBeNull()->is_public->toBeFalse()
        ->and($report->refresh())->status->toBe(Report::RESOLVED)->resolution->toBe('Collection hidden')->reviewed_by->toBe($this->admin->id)
        ->and($other->refresh()->status)->toBe(Report::RESOLVED);
});

it('clears a reported bio and removes photos', function () {
    $report = reportOf($this->sara, $this->reporter);

    Livewire::test(ManageReports::class)
        ->callAction(TestAction::make('clearBio')->table($report))
        ->assertHasNoActionErrors();

    expect($this->sara->refresh()->bio)->toBeNull()
        ->and($report->refresh()->resolution)->toBe('Bio cleared');

    $again = reportOf($this->sara, $this->reporter);
    Livewire::test(ManageReports::class)
        ->callAction(TestAction::make('removePhotos')->table($again))
        ->assertHasNoActionErrors();

    expect($again->refresh()->resolution)->toBe('Photo and cover removed');
});

it('suspends the user behind a report', function () {
    $this->sara->createToken('Pixel', ['mobile']);
    $report = reportOf($this->kitchen, $this->reporter);

    Livewire::test(ManageReports::class)
        ->callAction(TestAction::make('suspendUser')->table($report))
        ->assertHasNoActionErrors();

    expect($this->sara->refresh()->isSuspended())->toBeTrue()
        ->and($this->sara->tokens()->count())->toBe(0)
        ->and($report->refresh()->resolution)->toBe('User suspended');
});

it('dismisses a report without changing anything', function () {
    $report = reportOf($this->sara, $this->reporter);

    Livewire::test(ManageReports::class)
        ->callAction(TestAction::make('dismiss')->table($report))
        ->assertHasNoActionErrors();

    expect($report->refresh()->status)->toBe(Report::DISMISSED)
        ->and($this->sara->refresh()->bio)->toBe('Rude words');
});

it('suspends and unsuspends users from the users page', function () {
    Livewire::test(ListUsers::class)
        ->callAction(TestAction::make('suspend')->table($this->sara))
        ->assertHasNoActionErrors();

    expect($this->sara->refresh()->isSuspended())->toBeTrue();

    Livewire::test(ListUsers::class)
        ->callAction(TestAction::make('unsuspend')->table($this->sara))
        ->assertHasNoActionErrors();

    expect($this->sara->refresh()->isSuspended())->toBeFalse();
});

it('hides and un-hides collections from the collections page', function () {
    Livewire::test(ManageCollections::class)
        ->callAction(TestAction::make('hide')->table($this->kitchen))
        ->assertHasNoActionErrors();

    expect($this->kitchen->refresh()->hidden_at)->not->toBeNull();

    Livewire::test(ManageCollections::class)
        ->callAction(TestAction::make('unhide')->table($this->kitchen))
        ->assertHasNoActionErrors();

    expect($this->kitchen->refresh()->hidden_at)->toBeNull();
});
