<?php

namespace Hibira\Livewire\Components;

use Hibira\Laravel\Chat\Chat as HibiraChat;
use Hibira\Laravel\Chat\ChatException;
use Hibira\Livewire\HibiraLivewire;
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
        $user = $this->user();

        return $this->chat()->signIn($socketId, HibiraLivewire::chatUserId($user), ['name' => HibiraLivewire::chatUserName($user)]);
    }

    /** A fresh token for this conversation only, before the old one runs out. */
    #[Renderless]
    public function token(): array
    {
        return $this->chat()->userToken(HibiraLivewire::chatUserId($this->user()), 3600, $this->conversation);
    }

    /** Posts a message as the signed-in user, under the name your app gives them. */
    #[Renderless]
    public function send(string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 4000) {
            return null;
        }
        $user = $this->user();
        $fields = ['name' => HibiraLivewire::chatUserName($user)];

        return $this->chat()->sendMessage($this->conversation, HibiraLivewire::chatUserId($user), $text, $fields)['message'] ?? null;
    }

    public function render()
    {
        $user = auth()->user();
        $state = ['member' => false, 'error' => null];
        $view = ['room' => null, 'messages' => [], 'token' => null, 'endpoint' => null, 'me' => null, 'reads' => new \stdClass()];

        if (! $user) {
            $state['error'] = 'guest';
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
