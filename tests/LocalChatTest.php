<?php

namespace Hibira\Livewire\Tests;

use Hibira\Livewire\Components\Chat;
use Livewire\Livewire;

/**
 * <livewire:hibira-chat> on the customer-managed driver
 * (HIBIRA_CHAT_DRIVER=local, hibira-io/laravel 0.9+): the room reads and
 * writes the app's own database and Hibira carries only hints.
 */
class LocalChatTest extends TestCase
{
    protected $a;

    protected $b;

    protected $c;

    protected function setUp(): void
    {
        if (! class_exists('Hibira\\Laravel\\Chat\\Local\\LocalChat')
            || ! \Hibira\Laravel\HibiraServiceProvider::localChatSupported()) {
            $this->markTestSkipped('Needs hibira-io/laravel 0.9 with the local chat driver.');
        }
        parent::setUp();
        $file = (new \ReflectionClass('Hibira\\Laravel\\HibiraServiceProvider'))->getFileName();
        $this->loadMigrationsFrom(dirname($file, 2).'/database/migrations');
        $this->a = User::query()->create(['name' => 'Ana', 'email' => 'a@example.com']);
        $this->b = User::query()->create(['name' => 'Ben', 'email' => 'b@example.com']);
        $this->c = User::query()->create(['name' => 'Cleo', 'email' => 'c@example.com']);
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(['Hibira\\Laravel\\HibiraServiceProvider'], parent::getPackageProviders($app));
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('hibira.app_id', '1001');
        $app['config']->set('hibira.key', 'pk_test');
        $app['config']->set('hibira.secret', 'sk_test');
        $app['config']->set('hibira.chat.driver', 'local');
        $app['config']->set('hibira.chat.local.user_model', User::class);
        $app['config']->set('hibira.chat.local.outbox.delivery', 'worker');
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function chat()
    {
        return app('Hibira\\Laravel\\Chat\\Local\\LocalChat');
    }

    protected function room(): string
    {
        [$room] = $this->chat()->create($this->chat()->actor($this->a), 'group', [(string) $this->b->id], ['title' => 'Class 6A']);
        $this->chat()->send($this->chat()->actor($this->b), $room['id'], 'Hello from Ben');

        return $room['id'];
    }

    public function test_a_member_sees_the_room_from_the_app_database()
    {
        $id = $this->room();

        Livewire::actingAs($this->a)->test(Chat::class, ['conversation' => $id])
            ->assertViewHas('local', true)
            ->assertViewHas('channel', 'private-chat.'.$id)
            ->assertViewHas('token', null)
            ->assertViewHas('endpoint', url('api/chat/conversations/'.$id))
            ->assertViewHas('messages', fn ($m) => count($m) === 1 && $m[0]['text'] === 'Hello from Ben' && $m[0]['name'] === 'Ben')
            ->assertSee('Class 6A');
    }

    public function test_others_see_not_a_member()
    {
        $id = $this->room();

        Livewire::actingAs($this->c)->test(Chat::class, ['conversation' => $id])
            ->assertViewHas('state', fn ($s) => $s['member'] === false && $s['error'] === 'not_member')
            ->assertDontSee('Hello from Ben');
    }

    public function test_send_stores_the_message_once_per_client_id()
    {
        $id = $this->room();
        $room = Livewire::actingAs($this->a)->test(Chat::class, ['conversation' => $id]);

        $first = $room->call('send', '  Hi Ben  ', 'c-1')->effects['returns'][0] ?? null;
        $again = $room->call('send', 'Hi Ben', 'c-1')->effects['returns'][0] ?? null;

        $this->assertSame('Hi Ben', $first['text']);
        $this->assertSame(2, $first['seq']);
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame(2, $this->chat()->sync($this->chat()->actor($this->b), $id)['last_seq']);
    }

    public function test_managed_only_calls_are_closed()
    {
        $id = $this->room();
        $room = Livewire::actingAs($this->a)->test(Chat::class, ['conversation' => $id]);

        $room->call('token')->assertStatus(404);
        $room->call('signIn', '1.2')->assertStatus(404);
    }
}
