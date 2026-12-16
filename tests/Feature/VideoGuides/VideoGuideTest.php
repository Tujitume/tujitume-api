<?php

use App\Http\Controllers\Admin\VideoGuideAdminController;
use App\Models\Admin;
use App\Models\Auth\User;
use App\Models\Guides\VideoGuide;
use App\Support\Options;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

function videoGuide(array $attributes = []): VideoGuide
{
    return VideoGuide::create($attributes + [
        'topic' => 'program.funding_setup',
        'title' => 'Set up funding',
        'video_url' => 'https://www.youtube.com/watch?v=abcDEF12345',
        'language' => 'en',
        'is_published' => true,
        'published_at' => now(),
    ]);
}

it('lists every section of every portal in the shared options, each in at least one known portal', function () {
    $portals = Options::values('video_guide_portals');
    expect($portals)->toBe(['program_team', 'entrepreneur', 'service_provider', 'business_coach']);

    foreach (Options::list('video_guide_topics') as $topic) {
        expect($topic['meta']['portals'] ?? [])->not->toBeEmpty()
            ->and(array_diff($topic['meta']['portals'], $portals))->toBe([])
            ->and($topic['sw'])->not->toBe('');
    }
    expect($this->getJson('/api/v1/options')->json('data.video_guide_topics.0.meta.portals'))->toBe(['program_team']);
});

it('gives a signed-in person the published videos of their portal only, in section order', function () {
    videoGuide(['topic' => 'program.funding_setup', 'title' => 'Funding']);
    videoGuide(['topic' => 'program.create', 'title' => 'Create']);
    videoGuide(['topic' => 'program.create', 'title' => 'Draft one', 'is_published' => false, 'published_at' => null]);
    videoGuide(['topic' => 'entrepreneur.apply', 'title' => 'Apply']);

    $this->getJson('/api/v1/video-guides?portal=program_team')->assertUnauthorized();

    $user = User::factory()->create();
    $response = $this->actingAs($user)->getJson('/api/v1/video-guides?portal=program_team')->assertOk();

    // program.create comes before program.funding_setup in the options list
    expect($response->json('data.*.title'))->toBe(['Create', 'Funding'])
        ->and($response->json('data.0.provider'))->toBe('youtube')
        ->and($response->json('data.0.thumbnail_url'))->toBe('https://i.ytimg.com/vi/abcDEF12345/hqdefault.jpg')
        ->and($response->json('meta.topics'))->toContain('program.team_members');

    $this->actingAs($user)->getJson('/api/v1/video-guides?portal=entrepreneur')->assertOk()->assertJsonPath('data.0.title', 'Apply');
    $this->actingAs($user)->getJson('/api/v1/video-guides?portal=nobody')->assertUnprocessable();
});

it('tells which links can be played in the app', function () {
    expect(VideoGuide::providerOf('https://youtu.be/abcDEF12345'))->toBe('youtube')
        ->and(VideoGuide::providerOf('https://vimeo.com/123456'))->toBe('vimeo')
        ->and(VideoGuide::providerOf('https://www.loom.com/share/0123456789abcdef0123'))->toBe('loom')
        ->and(VideoGuide::providerOf('https://www.loom.com/looms/videos'))->toBeNull()
        ->and(VideoGuide::providerOf('https://cdn.example.com/guide.mp4'))->toBe('file')
        ->and(VideoGuide::providerOf('https://example.com/page'))->toBeNull()
        ->and(VideoGuide::providerOf('javascript:alert(1)'))->toBeNull()
        ->and(VideoGuideAdminController::seconds('3:45'))->toBe(225)
        ->and(VideoGuideAdminController::seconds('1:02:00'))->toBe(3720);
});

it('lets an admin add, publish, edit and delete a video, and keeps guests out', function () {
    $this->get('/admin/video-guides')->assertRedirect();

    $admin = Admin::create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => bcrypt('secret')]);
    $this->actingAs($admin, 'admin')->get('/admin/video-guides')->assertOk()->assertSee('Funding setup')->assertSee('Business Coaches');
    $this->get('/admin/video-guides/create?topic=program.create')->assertOk()->assertSee('Add video');

    $this->post('/admin/video-guides', ['topic' => 'program.create', 'title' => 'Bad', 'video_url' => 'https://example.com/page', 'language' => 'en'])
        ->assertSessionHasErrors('video_url');
    $this->post('/admin/video-guides', ['topic' => 'nope', 'title' => 'Bad', 'video_url' => 'https://youtu.be/abcDEF12345', 'language' => 'en'])
        ->assertSessionHasErrors('topic');

    $this->post('/admin/video-guides', [
        'topic' => 'program.create', 'title' => 'Create a program', 'video_url' => 'https://youtu.be/abcDEF12345',
        'duration' => '3:45', 'language' => 'sw', 'sort_order' => 2, 'is_published' => '0',
    ])->assertRedirect();

    $video = VideoGuide::sole();
    expect($video->is_published)->toBeFalse()
        ->and($video->duration_seconds)->toBe(225)
        ->and($video->created_by_admin_id)->toBe($admin->id);

    $this->post("/admin/video-guides/{$video->id}/publish")->assertRedirect();
    expect($video->fresh()->is_published)->toBeTrue()->and($video->fresh()->published_at)->not->toBeNull();

    $this->get("/admin/video-guides/{$video->id}/edit")->assertOk()->assertSee('3:45');
    $this->post("/admin/video-guides/{$video->id}", [
        'topic' => 'program.funding_setup', 'title' => 'Funding setup', 'video_url' => 'https://vimeo.com/123456', 'language' => 'en', 'is_published' => '1',
    ])->assertRedirect();
    expect($video->fresh()->only('topic', 'title', 'duration_seconds'))->toBe(['topic' => 'program.funding_setup', 'title' => 'Funding setup', 'duration_seconds' => null]);

    $this->get('/admin/video-guides?topic=program.funding_setup')->assertOk()->assertSee('Funding setup');
    $this->post("/admin/video-guides/{$video->id}/delete")->assertRedirect();
    expect(VideoGuide::count())->toBe(0);
});
