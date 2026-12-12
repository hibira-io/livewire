<?php

namespace Hibira\Livewire\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Hibira\Laravel\Chat\Chat as HibiraChat;
use Hibira\Livewire\Components\Chat;
use Hibira\Livewire\HibiraLivewire;
use Livewire\Livewire;

class ChatTest extends TestCase
{
    protected array $history = [];

    protected array $responses = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('hibira.app_id', '1001');
        $app['config']->set('hibira.key', 'pk_test');
        $app['config']->set('hibira.secret', 'sk_test');
    }

    /** Answers Chat API calls in order with [status, body] and records [method, path, query, body]. */
    protected function fakeHibira(array $responses): void
    {
        $this->history = [];
        $this->responses = $responses;
        $handler = function ($request) {
            parse_str($request->getUri()->getQuery(), $query);
            $this->history[] = [$request->getMethod(), $request->getUri()->getPath(), $query, json_decode((string) $request->getBody(), true)];
            [$status, $body] = array_shift($this->responses);

            return new FulfilledPromise(new Response($status, [], json_encode($body)));
        };
        $this->app->instance(HibiraChat::class, new HibiraChat(config('hibira'), new Client(['handler' => HandlerStack::create($handler)])));
    }

    protected function conversation(array $members): array
    {
        return [200, ['conversation' => ['id' => 'class-6a', 'name' => 'Grade 6 A', 'members' => array_map(fn ($id) => ['user_id' => (string) $id, 'read_seq' => 1], $members), 'last_seq' => 2]]];
    }

    public function test_guests_see_a_sign_in_note(): void
    {
        $this->fakeHibira([]);

        Livewire::test(Chat::class, ['conversation' => 'class-6a'])->assertSee('Sign in to see this conversation.');
        $this->assertSame([], $this->history);
    }

    public function test_people_outside_the_conversation_see_nothing_of_it(): void
    {
        $user = User::create(['name' => 'Arjun', 'email' => 'arjun@example.com']);
        $this->fakeHibira([$this->conversation([99])]);

        Livewire::actingAs($user)->test(Chat::class, ['conversation' => 'class-6a'])
            ->assertSee("You're not in this conversation.")
            ->assertDontSee('Grade 6 A');
        $this->assertCount(1, $this->history);
    }

    public function test_a_member_gets_history_and_a_token_for_this_conversation_only(): void
    {
        $user = User::create(['name' => 'Priya', 'email' => 'priya@example.com']);
        $this->fakeHibira([
            $this->conversation([$user->id, 99]),
            [200, ['messages' => [['seq' => 1, 'sender' => '99', 'name' => 'Meera', 'kind' => 'text', 'text' => 'Homework is on page 12', 'created_at' => '2026-12-12T08:00:00Z']], 'last_seq' => 1]],
        ]);

        $html = Livewire::actingAs($user)->test(Chat::class, ['conversation' => 'class-6a', 'limit' => 20])
            ->assertSee('Grade 6 A')
            ->assertSee('Homework is on page 12')
            ->html();

        $this->assertSame(['GET', '/apps/1001/chat/conversations/class-6a/messages'], array_slice($this->history[1], 0, 2));
        $this->assertSame('20', $this->history[1][2]['last']);
        $this->assertStringContainsString('/apps/1001/chat/me/conversations/class-6a', str_replace('\/', '/', $html));
        $this->assertSame(1, preg_match('/eyJ[\w-]+\.([\w-]+)\.[\w-]+/', $html, $m));
        $claims = json_decode(base64_decode(strtr($m[1], '-_', '+/')), true);
        $this->assertSame((string) $user->id, $claims['sub']);
        $this->assertSame('class-6a', $claims['conv']);
    }

    public function test_send_posts_as_the_user_under_their_app_name(): void
    {
        $user = User::create(['name' => 'Priya', 'email' => 'priya@example.com']);
        HibiraLivewire::memberUsing(fn ($u) => ['name' => 'Ms Priya']);
        $this->fakeHibira([
            $this->conversation([$user->id]),
            [200, ['messages' => [], 'last_seq' => 0]],
            [201, ['message' => ['seq' => 3, 'sender' => (string) $user->id, 'name' => 'Ms Priya', 'kind' => 'text', 'text' => 'Hello class']]],
        ]);

        $component = Livewire::actingAs($user)->test(Chat::class, ['conversation' => 'class-6a']);
        $component->call('send', '  Hello class ')->assertReturned(fn ($m) => $m['seq'] === 3);

        [$method, $path, , $body] = $this->history[2];
        $this->assertSame(['POST', '/apps/1001/chat/conversations/class-6a/messages'], [$method, $path]);
        $this->assertSame(['user_id' => (string) $user->id, 'text' => 'Hello class', 'name' => 'Ms Priya'], $body);

        $component->call('send', '   ');
        $this->assertCount(3, $this->history);
    }

    public function test_sign_in_signs_the_connection_as_the_user(): void
    {
        $user = User::create(['name' => 'Priya', 'email' => 'priya@example.com']);
        $this->fakeHibira([$this->conversation([$user->id]), [200, ['messages' => []]]]);

        Livewire::actingAs($user)->test(Chat::class, ['conversation' => 'class-6a'])
            ->call('signIn', '123.456')
            ->assertReturned(function ($auth) use ($user) {
                $data = '{"id":"'.$user->id.'","user_info":{"name":"Priya"}}';

                return $auth['user_data'] === $data && $auth['auth'] === 'pk_test:'.hash_hmac('sha256', '123.456::user::'.$data, 'sk_test');
            });
    }

    public function test_the_chat_name_comes_from_the_trait_unless_member_using_is_set(): void
    {
        $user = new class(['id' => 5, 'name' => 'priya']) extends User {
            public function hibiraChatName(): ?string
            {
                return 'Priya Raman';
            }
        };

        $this->assertSame('Priya Raman', HibiraLivewire::chatUserName($user));
        HibiraLivewire::memberUsing(fn ($u) => ['name' => 'Ms Priya']);
        $this->assertSame('Ms Priya', HibiraLivewire::chatUserName($user));
    }

    public function test_a_hibira_error_shows_a_retry_note(): void
    {
        $user = User::create(['name' => 'Priya', 'email' => 'priya@example.com']);
        $this->fakeHibira([[500, ['error' => 'boom']]]);

        Livewire::actingAs($user)->test(Chat::class, ['conversation' => 'class-6a'])
            ->assertSee("Chat isn't available right now.");
    }
}
