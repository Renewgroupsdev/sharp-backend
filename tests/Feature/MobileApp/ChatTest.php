<?php

namespace Tests\Feature\MobileApp;

use App\Enums\Role;
use App\Models\Batch;
use App\Models\User;
use App\Services\CommunityMessageService;
use App\Support\MobileRoleId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $priya;

    protected User $arun;

    protected function setUp(): void
    {
        parent::setUp();

        $batch = Batch::create(['name' => 'Batch 1', 'start_date' => today()->subMonth(), 'end_date' => today()->addMonth(), 'seats' => 50, 'status' => 'running']);
        $other = Batch::create(['name' => 'Batch 2', 'start_date' => today()->subMonth(), 'end_date' => today()->addMonth(), 'seats' => 50, 'status' => 'running']);
        $this->admin = User::factory()->role(Role::Admin)->create(['name' => 'Admin']);
        $this->priya = User::factory()->create(['name' => 'Priya', 'batch_id' => $batch->id]);
        $this->arun = User::factory()->create(['name' => 'Arun', 'batch_id' => $other->id]);
    }

    private function url(User $as, string $path): string
    {
        Sanctum::actingAs($as);

        return '/api/mobile/'.MobileRoleId::of($as->role).'/chat/'.$path;
    }

    private function group(string $title = 'Interview prep', string $kind = 'group'): string
    {
        return $this->postJson($this->url($this->admin, 'conversations'), ['kind' => $kind, 'title' => $title, 'member_ids' => [(string) $this->priya->id]])
            ->assertCreated()->assertJsonPath('code', 'CREATED')->json('data.item.id');
    }

    public function test_the_chat_list_has_items_tabs_stats_and_capabilities(): void
    {
        $id = $this->group();

        $this->getJson($this->url($this->priya, 'conversations'))->assertOk()
            ->assertJsonStructure(['data' => ['items' => [['id', 'kind', 'scope', 'title', 'created_by', 'member_ids', 'member_count', 'pinned', 'unread', 'last_message', 'actions']], 'stats', 'tabs', 'capabilities' => ['create_group', 'create_channel', 'manage']], 'meta' => ['pagination']])
            ->assertJsonFragment(['id' => $id, 'kind' => 'group', 'scope' => 'custom'])
            ->assertJsonPath('data.capabilities.create_group', false);
        $this->getJson($this->url($this->priya, 'conversations?tab=announcement'))->assertOk()->assertJsonMissing(['id' => $id]);
    }

    public function test_creating_a_group_needs_a_valid_body_and_a_free_name(): void
    {
        $this->group('Interview prep');

        $url = $this->url($this->admin, 'conversations');
        $this->postJson($url, ['kind' => 'group', 'title' => 'interview prep', 'member_ids' => [(string) $this->priya->id]])->assertStatus(409)->assertJsonPath('code', 'CONFLICT');
        $this->postJson($url, ['kind' => 'forum', 'title' => 'X', 'member_ids' => []])->assertUnprocessable()->assertJsonStructure(['errors' => ['kind', 'title', 'member_ids']]);
        $this->postJson($url, ['kind' => 'group', 'title' => 'Ghosts', 'member_ids' => ['999999']])->assertUnprocessable();
        $this->postJson($this->url($this->priya, 'conversations'), ['kind' => 'group', 'title' => 'Mine', 'member_ids' => [(string) $this->arun->id]])->assertForbidden();
    }

    public function test_posting_pinning_and_reading_a_conversation(): void
    {
        $id = $this->group();

        $sent = $this->postJson($this->url($this->priya, "conversations/{$id}/messages"), ['type' => 'text', 'text' => ' Hello all '])
            ->assertCreated()->assertJsonPath('data.item.text', 'Hello all')->assertJsonPath('data.item.type', 'text')->assertJsonPath('data.item.sender_name', 'Priya');
        $mid = $sent->json('data.item.id');
        $this->postJson($this->url($this->priya, "conversations/{$id}/messages"), ['text' => ''])->assertUnprocessable();

        $this->getJson($this->url($this->priya, "conversations/{$id}/messages?limit=1"))->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('meta.next_cursor', null);
        $this->getJson($this->url($this->priya, "conversations/{$id}/messages?limit=101"))->assertUnprocessable();

        $this->postJson($this->url($this->priya, "conversations/{$id}/messages/{$mid}/pin"))->assertOk()->assertJsonPath('data.item.pinned', true);
        $this->getJson($this->url($this->priya, 'pinned?conversation_id='.$id))->assertOk()->assertJsonPath('data.items.0.message.id', $mid);
        $this->postJson($this->url($this->priya, "conversations/{$id}/messages/{$mid}/unpin"))->assertOk()->assertJsonPath('data.item.pinned', false);

        $this->postJson($this->url($this->priya, "conversations/{$id}/pin"))->assertOk()->assertJsonPath('data.item.pinned', true);
        $this->postJson($this->url($this->priya, "conversations/{$id}/unpin"))->assertOk()->assertJsonPath('data.item.pinned', false);

        $this->getJson($this->url($this->admin, "conversations/{$id}"))->assertOk()->assertJsonPath('data.item.unread', 1);
        $this->postJson($this->url($this->admin, "conversations/{$id}/read"))->assertOk()->assertJsonPath('data.unread', 0);
    }

    public function test_history_is_paged_with_before_and_polled_with_after(): void
    {
        $id = $this->group();
        foreach (['one', 'two', 'three'] as $text) {
            $this->postJson($this->url($this->priya, "conversations/{$id}/messages"), ['text' => $text])->assertCreated();
        }

        $page = $this->getJson($this->url($this->priya, "conversations/{$id}/messages?limit=2"))->assertOk()->assertJsonPath('data.items.0.text', 'two');
        $cursor = $page->json('meta.next_cursor');
        $this->assertNotNull($cursor);
        $this->getJson($this->url($this->priya, "conversations/{$id}/messages?limit=2&before={$cursor}"))->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.text', 'one')->assertJsonPath('meta.next_cursor', null);
        $this->getJson($this->url($this->priya, "conversations/{$id}/messages?after={$cursor}"))->assertOk()->assertJsonCount(1, 'data.items');
    }

    public function test_an_attachment_sends_as_an_image_message(): void
    {
        $id = $this->group();

        $this->post($this->url($this->priya, "conversations/{$id}/messages"), ['attachment' => UploadedFile::fake()->image('pic.png')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.item.type', 'image')->assertJsonPath('data.item.attachment.name', 'pic.png');
    }

    public function test_someone_outside_the_group_is_refused(): void
    {
        $id = $this->group();

        $this->getJson($this->url($this->arun, "conversations/{$id}"))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->getJson($this->url($this->arun, "conversations/{$id}/messages"))->assertForbidden();
        $this->postJson($this->url($this->arun, "conversations/{$id}/messages"), ['text' => 'Let me in'])->assertForbidden();
        $this->getJson($this->url($this->arun, 'conversations/999999'))->assertNotFound();
        $this->getJson($this->url($this->priya, 'conversations?manage=1'))->assertForbidden();
    }

    public function test_a_failed_write_rolls_everything_back(): void
    {
        $id = $this->group();
        $this->mock(CommunityMessageService::class, function ($mock) use ($id) {
            $mock->shouldReceive('post')->andReturnUsing(function () use ($id) {
                DB::table('community_messages')->insert(['group_id' => $id, 'user_id' => $this->priya->id, 'body' => 'half written', 'created_at' => now(), 'updated_at' => now()]);
                throw new \RuntimeException('boom');
            });
        });

        $this->postJson($this->url($this->priya, "conversations/{$id}/messages"), ['text' => 'Hi'])
            ->assertStatus(500)->assertJsonPath('code', 'SERVER_ERROR')->assertJsonPath('success', false);
        $this->assertDatabaseCount('community_messages', 0);
    }
}
