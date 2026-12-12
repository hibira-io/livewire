<?php

namespace Hibira\Livewire\Components;

use Hibira\Laravel\Chat\Chat as HibiraChat;
use Hibira\Laravel\Chat\ChatException;
use Hibira\Livewire\HibiraLivewire;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * <livewire:hibira-chat conversation="class-6a" />: a Hibira Chat API
 * conversation with its history, live messages, typing and read receipts.
 *
 * Your server creates the conversation and its members (Hibira::chat()).
 * The browser reads history and marks messages read straight from Hibira
 * with a token that reaches only this conversation; messages are sent
 * through this component, so the sender's name comes from your app.
 *
 * With HIBIRA_CHAT_DRIVER=local (hibira-io/laravel 0.9+) the same room
 * reads and writes your own database instead: the browser calls your
 * app's /api/chat routes and listens on private-chat.{id} for hints.
 */
class Chat extends Component
{
    #[Locked]
    public string $conversation = '';

    #[Locked]
    public ?string $title = null;

    #[Locked]
    public string $height = '28rem';

    #[Locked]
    public int $limit = 50;

    public function mount(string $conversation, ?string $title = null, ?string $height = null, int $limit = 50): void
    {
        $this->conversation = $conversation;
        $this->title = $title;
        $this->height = $height ?: '28rem';
        $this->limit = max(1, min($limit, 200));
    }

    /** Signs this page's connection in as the user, so chat.* events reach it. */
    #[Renderless]
    public function signIn(string $socketId): array
    {
        abort_if($this->local() !== null, 404);
        $user = $this->user();

        return $this->chat()->signIn($socketId, HibiraLivewire::chatUserId($user), ['name' => HibiraLivewire::chatUserName($user)]);
    }

    /** A fresh token for this conversation only, before the old one runs out. */
    #[Renderless]
    public function token(): array
    {
        abort_if($this->local() !== null, 404);
        return $this->chat()->userToken(HibiraLivewire::chatUserId($this->user()), 3600, $this->conversation);
    }

    /** Posts a message as the signed-in user, under the name your app gives them. */
    #[Renderless]
    public function send(string $text, ?string $clientId = null): ?array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 4000) {
            return null;
        }
        $user = $this->user();

        if ($local = $this->local()) {
            $actor = $local->actor($user);
            $limit = (int) config('hibira.chat.local.rate_limits.send', 30);
            if (RateLimiter::tooManyAttempts('hibira-chat-send:'.$actor->id, $limit)) {
                abort(429);
            }
            RateLimiter::hit('hibira-chat-send:'.$actor->id, 60);
            [$message] = $local->send($actor, $this->conversation, $text, $clientId ? ['client_id' => $clientId] : []);

            return $message;
        }
        $fields = ['name' => HibiraLivewire::chatUserName($user)];

        return $this->chat()->sendMessage($this->conversation, HibiraLivewire::chatUserId($user), $text, $fields)['message'] ?? null;
    }

    public function render()
    {
        $user = auth()->user();
        $state = ['member' => false, 'error' => null];
        $view = ['room' => null, 'messages' => [], 'token' => null, 'endpoint' => null, 'me' => null, 'reads' => new \stdClass()];

        $view += ['local' => false, 'channel' => null, 'rev' => 0, 'csrf' => null];

        if (! $user) {
            $state['error'] = 'guest';
        } elseif ($local = $this->local()) {
            $this->renderLocal($local, $user, $state, $view);
        } else {
            $me = HibiraLivewire::chatUserId($user);
            $view['me'] = $me;
            try {
                $chat = $this->chat();
                $conversation = $chat->getConversation($this->conversation)['conversation'] ?? null;
                $members = array_map(fn ($m) => (string) ($m['user_id'] ?? ''), $conversation['members'] ?? []);
                if ($conversation && in_array($me, $members, true)) {
                    $state['member'] = true;
                    $view['room'] = $conversation;
                    $reads = [];
                    foreach ($conversation['members'] ?? [] as $m) {
                        $reads[(string) $m['user_id']] = (int) ($m['read_seq'] ?? 0);
                    }
                    $view['reads'] = (object) $reads;
                    $view['messages'] = $chat->messages($this->conversation, null, null, $this->limit)['messages'] ?? [];
                    $view['token'] = $chat->userToken($me, 3600, $this->conversation);
                    $view['endpoint'] = $chat->clientUrl().'/conversations/'.rawurlencode($this->conversation);
                } else {
                    $state['error'] = 'not_member';
                }
            } catch (ChatException $e) {
                report($e);
                $state['error'] = 'unavailable';
            }
        }

        return view('hibira-livewire::livewire.chat', $view + ['state' => $state]);
    }

    /** The room from your own database (HIBIRA_CHAT_DRIVER=local). */
    protected function renderLocal($local, $user, array &$state, array &$view): void
    {
        try {
            $actor = $local->actor($user);
            $room = $local->show($actor, $this->conversation);
        } catch (\Throwable $e) {
            if (method_exists($e, 'status') && $e->status() === 404) {
                $state['error'] = 'not_member';
            } else {
                report($e);
                $state['error'] = 'unavailable';
            }

            return;
        }
        $reads = [];
        foreach ($room['members'] ?? [] as $m) {
            $reads[(string) $m['user_id']] = (int) ($m['last_read_seq'] ?? 0);
        }
        $state['member'] = true;
        $view['me'] = $actor->id;
        $view['room'] = $room;
        $view['reads'] = (object) $reads;
        $view['messages'] = $local->history($actor, $this->conversation, (int) $room['last_seq'] + 1, $this->limit)['messages'];
        $view['local'] = true;
        $view['channel'] = $room['channel'];
        $view['rev'] = (int) $room['rev'];
        $view['csrf'] = csrf_token();
        $view['endpoint'] = url(trim((string) config('hibira.chat.local.prefix', 'api/chat'), '/')).'/conversations/'.rawurlencode($this->conversation);
    }

    /** The customer-managed chat service, when the app runs HIBIRA_CHAT_DRIVER=local. */
    protected function local()
    {
        $class = 'Hibira\\Laravel\\Chat\\Local\\LocalChat';
        $provider = 'Hibira\\Laravel\\HibiraServiceProvider';
        if (! class_exists($class) || ! method_exists($provider, 'localChatEnabled') || ! $provider::localChatEnabled(app())) {
            return null;
        }

        return app($class);
    }

    protected function user()
    {
        $user = auth()->user();
        abort_unless($user, 401);

        return $user;
    }

    protected function chat(): HibiraChat
    {
        return app(HibiraChat::class);
    }
}
