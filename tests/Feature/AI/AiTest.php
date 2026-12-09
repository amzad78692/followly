<?php

use App\AI\Intelligence;
use App\AI\OpenAI;
use App\Enums\DigestFrequency;
use App\Events\PostsSynced;
use App\Filament\Pages\AiControls;
use App\Jobs\GenerateBriefing;
use App\Jobs\TagPost;
use App\Models\Admin;
use App\Models\AiBriefing;
use App\Models\AiUsage;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\AiBudgetReached;
use App\Notifications\NewPostsDigest;
use App\Settings\AiSettings;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

function fakeOpenAi(array ...$answers): void
{
    $sequence = Http::sequence();
    foreach ($answers as $answer) {
        $sequence->push([
            'choices' => [['message' => ['content' => json_encode($answer)]]],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500],
        ]);
    }

    Http::fake(['api.openai.com/*' => $sequence]);
}

beforeEach(function () {
    config([
        'services.openai.key' => 'test-key',
        'services.openai.models' => ['small' => 'gpt-6.1-terra', 'large' => 'gpt-6.2-sol'],
        'services.openai.prices' => ['gpt-6.1-terra' => [0.25, 2.0], 'gpt-6.2-sol' => [1.25, 10.0]],
        'services.openai.monthly_budget_usd' => 0,
    ]);
});

describe('client', function () {
    it('asks for schema JSON and logs tokens and cost per day and model', function () {
        fakeOpenAi(['ok' => true], ['ok' => false]);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['ok'], 'properties' => ['ok' => ['type' => 'boolean']]];

        expect(app(OpenAI::class)->json('small', 'Say ok', 'hi', 'ok', $schema))->toBe(['ok' => true])
            ->and(app(OpenAI::class)->json('small', 'Say ok', 'hi', 'ok', $schema))->toBe(['ok' => false]);

        Http::assertSent(fn (Request $request) => $request['model'] === 'gpt-6.1-terra'
            && $request['response_format']['json_schema']['schema'] === $schema
            && $request->hasHeader('Authorization', 'Bearer test-key'));

        $usage = AiUsage::sole();
        expect($usage->model)->toBe('gpt-6.1-terra')
            ->and($usage->input_tokens)->toBe(2000)
            ->and($usage->output_tokens)->toBe(1000)
            ->and((float) $usage->cost_usd)->toBe(0.0025); // 2 × (1000 × 0.25 + 500 × 2) / 1M
    });

    it('returns null without calling when there is no key, AI is paused or the budget is reached', function () {
        Http::fake();
        $ai = fn () => app(OpenAI::class)->json('small', 'x', 'y', 'z', ['type' => 'object']);

        config(['services.openai.key' => null]);
        expect($ai())->toBeNull();

        config(['services.openai.key' => 'test-key']);
        $settings = app(AiSettings::class);
        $settings->paused = true;
        $settings->save();
        expect($ai())->toBeNull();

        $settings->paused = false;
        $settings->save();
        config(['services.openai.monthly_budget_usd' => 1]);
        AiUsage::create(['date' => today(), 'model' => 'gpt-6.2-sol', 'cost_usd' => 1.5]);
        expect($ai())->toBeNull();

        Http::assertNothingSent();
    });

    it('emails admins once when a call reaches the budget', function () {
        Notification::fake();
        $admin = Admin::factory()->create();
        config(['services.openai.monthly_budget_usd' => 0.001]);
        fakeOpenAi(['ok' => true]);

        app(OpenAI::class)->json('small', 'x', 'y', 'z', ['type' => 'object']);
        app(OpenAI::class)->json('small', 'x', 'y', 'z', ['type' => 'object']); // budget reached: not sent

        Notification::assertSentToTimes($admin, AiBudgetReached::class, 1);
        Http::assertSentCount(1);
    });
});

it('lets admins see AI spend and pause AI', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(Admin::factory()->create(), 'admin');
    config(['services.openai.monthly_budget_usd' => 20]);
    AiUsage::create(['date' => today(), 'model' => 'gpt-6.2-sol', 'cost_usd' => 3.5]);

    Livewire::test(AiControls::class)
        ->assertSee('$3.50 of $20.00 budget')
        ->fillForm(['paused' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(OpenAI::class)->available())->toBeFalse();
});

describe('tagging', function () {
    it('queues new posts that have text', function () {
        Queue::fake();
        $withText = Post::factory()->text()->create(['body' => 'Match day!']);
        $empty = Post::factory()->text()->create(['body' => '']);

        event(new PostsSynced($withText->account, new Collection([$withText, $empty])));

        Queue::assertPushed(TagPost::class, fn (TagPost $job) => $job->postIds === [$withText->id]);
    });

    it('attaches topics, hashtags and a summary', function () {
        $football = Topic::factory()->create(['name' => 'Football', 'slug' => 'football']);
        $post = Post::factory()->text()->create(['body' => 'What a goal in the derby tonight #goal']);
        fakeOpenAi(['posts' => [
            ['id' => $post->id, 'topics' => ['Football', 'Derby Day'], 'hashtags' => ['#goal', 'derby'], 'summary' => 'A great derby goal.'],
            ['id' => 999999, 'topics' => ['Ignored'], 'hashtags' => [], 'summary' => 'Not sent'],
        ]]);

        (new TagPost([$post->id]))->handle(app(OpenAI::class));

        $post->refresh();
        expect($post->topics->pluck('slug')->sort()->values()->all())->toBe(['derby-day', 'football'])
            ->and($post->topics->firstWhere('slug', 'football')->id)->toBe($football->id)
            ->and($post->summary)->toBe('A great derby goal.')
            ->and($post->hashtags)->toBe(['goal', 'derby'])
            ->and($post->summarized_at)->not->toBeNull()
            ->and(Topic::count())->toBe(2);
    });

    it('sets creator topic weights from tagged posts', function () {
        $account = InfluencerAccount::factory()->create();
        $topic = Topic::factory()->create();
        $posts = Post::factory()->count(4)->create(['influencer_account_id' => $account->id, 'summarized_at' => now(), 'published_at' => now()->subDay()]);
        $posts->take(3)->each(fn ($post) => $post->topics()->attach($topic));

        $this->artisan('topics:weights')->assertSuccessful();

        expect((float) DB::table('influencer_topic')->where('influencer_id', $account->influencer_id)->value('weight'))->toBe(0.75);
    });
});

describe('briefing and page', function () {
    beforeEach(function () {
        $this->user = User::factory()->create(['email_digest' => DigestFrequency::Daily]);
        $this->influencer = Influencer::factory()->create(['name' => 'Briefing Creator']);
        $this->account = InfluencerAccount::factory()->create(['influencer_id' => $this->influencer->id]);
        $this->user->follow($this->influencer);
        $this->topic = Topic::factory()->create(['name' => 'Space Travel', 'slug' => 'space-travel']);
        $this->post = Post::factory()->create([
            'influencer_account_id' => $this->account->id,
            'published_at' => now()->subHours(2),
            'summary' => 'Rocket launch recap.',
            'summarized_at' => now(),
        ]);
        $this->post->topics()->attach($this->topic);
    });

    it('writes the daily briefing and adds it to the daily digest', function () {
        fakeOpenAi([
            'headline' => 'Rockets everywhere',
            'takeaway' => '',
            'sections' => [['topic' => 'Space Travel', 'summary' => 'Briefing Creator covered a launch.', 'post_ids' => [$this->post->id, 424242]]],
        ]);

        (new GenerateBriefing($this->user->id))->handle(app(OpenAI::class), app(Intelligence::class));
        (new GenerateBriefing($this->user->id))->handle(app(OpenAI::class), app(Intelligence::class)); // already written today

        Http::assertSentCount(1);
        $briefing = AiBriefing::sole();
        expect($briefing->content['headline'])->toBe('Rockets everywhere')
            ->and($briefing->content['sections'][0]['post_ids'])->toBe([$this->post->id])
            ->and($briefing->content['compare'])->toBeNull();

        Notification::fake();
        $this->artisan('notifications:digest daily')->assertSuccessful();
        Notification::assertSentTo($this->user, NewPostsDigest::class, fn ($n) => $n->briefing?->is($briefing)
            && str_contains(implode(' ', $n->toMail($this->user)->introLines), 'Briefing Creator covered a launch.'));
    });

    it('renders the page and saves AI preferences', function () {
        AiBriefing::create(['user_id' => $this->user->id, 'date' => today(), 'content' => [
            'headline' => 'Rockets everywhere',
            'sections' => [['topic' => 'Space Travel', 'summary' => 'A launch.', 'post_ids' => [$this->post->id]]],
            'compare' => null,
        ]]);
        $this->actingAs($this->user);

        $this->get('/intelligence')->assertOk()
            ->assertSee('Rockets everywhere')
            ->assertSee('Rocket launch recap.')
            ->assertSee('Space Travel')
            ->assertSee('Hot')
            ->assertSee('Smart Catch-Up');

        Volt::test('intelligence')
            ->set('topics', [$this->topic->id])
            ->set('style', 'detailed')
            ->set('digest', 'weekly')
            ->call('save')
            ->assertHasNoErrors();

        $this->user->refresh();
        expect($this->user->followedTopics->pluck('id')->all())->toBe([$this->topic->id])
            ->and($this->user->user_preferences['ai']['summary_style'])->toBe('detailed')
            ->and($this->user->email_digest)->toBe(DigestFrequency::Weekly);
    });
});
