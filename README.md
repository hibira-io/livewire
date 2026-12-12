# Realtime Livewire components on Hibira

[![ci](https://github.com/hibira-io/livewire/actions/workflows/ci.yml/badge.svg)](https://github.com/hibira-io/livewire/actions/workflows/ci.yml)

Drop-in pieces for Livewire 3 and 4 apps on [Hibira](https://hibira.io):

- **`<x-hibira-whos-here />`**: avatars of the signed-in people on the same page, live.
- **`<livewire:hibira-batch-progress :batch="$id" />`**: a job batch's progress bar that moves as the queue works, with no `wire:poll`.
- **`<x-hibira-connection-status />`**: a dot that shows whether the realtime connection is up.
- **`<livewire:hibira-chat conversation="..." />`**: a chat room with saved history, live messages, typing and read receipts, on the [Hibira Chat API](https://hibira.io/chat-api).

![Who's here, connection light and a batch progress bar](art/progress-en-desktop-light.png)

Laravel 10 to 13, PHP 8.1+.

## Install

```sh
composer require hibira-io/livewire
php artisan hibira:install
```

`hibira:install` (from [hibira-io/laravel](https://github.com/hibira-io/laravel))
sets `BROADCAST_CONNECTION=hibira` and writes `resources/js/echo.js`. Fill in
the `HIBIRA_*` values from [hibira.io/portal](https://hibira.io/portal), then
`npm install laravel-echo pusher-js` and import `./echo` in
`resources/js/app.js`. The components use `window.Echo`. Run a queue worker
for the progress bar (`php artisan queue:work`).

## Who's here

```blade
<x-hibira-whos-here />
<x-hibira-whos-here room="order-{{ $order->id }}" :max="3" />
```

By default, people on the same path meet. `room` puts everyone on any page
with that room together, such as the order page and its edit form. Your own
avatar is left out unless you pass `:self="true"`. It shows nothing to
guests.

What others see is the user's ID, `name` and `avatar` (a URL, from
`avatar_url` or Jetstream's `profile_photo_url` when the model has one).
Change it, or limit who may join a room, in a service provider:

```php
use Hibira\Livewire\HibiraLivewire;

HibiraLivewire::memberUsing(fn ($user) => ['name' => $user->nickname, 'avatar' => $user->avatar]);
HibiraLivewire::authorizeRoomsUsing(fn ($user, string $room) => $user->team_id !== null);
```

The package authorizes its presence channel
(`presence-hibira-livewire.room.{room}`) itself; `routes/channels.php` stays
as it is.

## Batch progress

```php
$batch = Bus::batch($jobs)->dispatch();
$this->batchId = $batch->id;
```

```blade
<livewire:hibira-batch-progress :batch="$batchId" label="Importing customers" :key="$batchId" />
```

After every batched job, the package sends the batch's progress to that
bar's private channel. It only sends when the whole-number percentage, the
failure count or the finished state changes, so a batch of 10,000 jobs costs
about 100 messages. The bar catches up on its own after a reconnect. When the
batch finishes, it dispatches a Livewire event:

```php
#[On('hibira-batch-finished')]
public function imported(string $batchId, int $failed): void
{
    $this->dispatch('notify', $failed ? "$failed rows failed" : 'Import done');
}
```

The channel name carries an HMAC of the batch ID signed with your app key,
so only pages that rendered the bar can listen to it. Jobs need the usual
`Batchable` and `InteractsWithQueue` traits; encrypted jobs
(`ShouldBeEncrypted`) work too. `HIBIRA_LIVEWIRE_BATCHES=false` turns the
listener off.

## Chat

```blade
<livewire:hibira-chat conversation="class-6a" />
<livewire:hibira-chat :conversation="'order-'.$order->id" title="Order help" height="32rem" :limit="30" />
```

![A Hibira chat room in Livewire](art/chat-en-desktop-light.png)

The room is a [Hibira Chat API](https://hibira.io/chat-api) conversation, so
messages are saved and every member's other devices and apps (the iOS,
Android, Flutter and React Native UI kits) see the same history. Create the conversation and its members from your own
code, for example when a class or an order is made:

```php
use Hibira\Laravel\Facades\Hibira;

Hibira::chat()->syncMembers('class-6a', $class->students->pluck('parent_id'), ['name' => 'Grade 6 A']);
```

Only members see the room; anyone else gets a short note instead.
What the component does:

- Shows the last 50 messages (`:limit`) and loads earlier ones on request.
- New messages, typing and "Seen" arrive live: the component signs the
  page's connection in as the user (`pusher.signin()`), so Chat needs no
  channel authorization per room. It catches up after a reconnect.
- A message is sent through your app (a Livewire call), as the user. The
  ID is `hibiraChatId()` from the `HasHibiraChat` trait, or the auth
  identifier. The name is the one `HibiraLivewire::memberUsing()` gives,
  else `hibiraChatName()`, else `name`.
- Reading history and marking messages read go straight from the browser to
  Hibira, with a one-hour token that reaches only this conversation and
  renews itself.

It needs pusher-js 7.1 or later on `window.Echo` (Echo's `pusher` or
`reverb` broadcaster). Set `--hibira-chat-accent` to change the bubble
colour.

### Keep the messages in your own database

With `hibira-io/laravel` 0.9 and `HIBIRA_CHAT_DRIVER=local`, the same
component stores everything in your app's database instead of Hibira:

```sh
php artisan hibira:chat:install --driver=local && php artisan migrate
```

```php
use Hibira\Laravel\Chat\Local\LocalChat;

$chat = app(LocalChat::class);
[$room] = $chat->create($chat->actor($teacher), 'group', $class->students->pluck('parent_id')->all(), ['title' => 'Grade 6 A']);
```

```blade
<livewire:hibira-chat :conversation="$room['id']" />
```

- Messages are sent through the component into your database, in one
  transaction with their hint. Hibira only sends the hint (`{"seq": 7,
  "rev": 12}`) on `private-chat.{id}`; the page then loads what changed from
  your app's `/api/chat` routes with the user's session.
- Channel auth for `private-chat.{id}` is your app's `/broadcasting/auth`,
  members only. Removing a member ends their access at once.
- No Chat API plan or token is involved, and nothing falls back to Hibira's
  storage. See the [hibira-io/laravel README](https://github.com/hibira-io/laravel#chat-in-your-own-database-customer-managed)
  for the outbox, routes and settings.

## Connection light

```blade
<x-hibira-connection-status />        {{-- dot, text for screen readers and as a tooltip --}}
<x-hibira-connection-status label />  {{-- dot and text --}}
```

## Livewire listeners you already have

Livewire's own Echo listeners work on Hibira unchanged:

```php
#[On('echo-private:orders.{order.id},OrderShipped')]
public function refreshOrder(): void
{
    $this->order->refresh();
}
```

## Customising

Texts are in en, ja, ko, zh_TW, zh_CN, th and vi. Publish them with
`php artisan vendor:publish --tag=hibira-livewire-lang`, and the views with
`--tag=hibira-livewire-views`. The components use inline styles only, so
they need no CSS build; set `--hibira-ring` for the avatar ring colour.

## Development

```sh
composer install
composer test
```

## License

[MIT](LICENSE)

## 中文摘要

给 Livewire 3/4 用的即时组件，跑在 [Hibira](https://hibira.io) 上：

- `<x-hibira-whos-here />`：显示同一页面上其他已登录用户的头像，会即时更新；`room` 可以让不同页面共用一个房间。
- `<livewire:hibira-batch-progress :batch="$id" />`：job batch 的进度条，不用 `wire:poll`。只有百分比整数、失败数或完成状态变化时才发消息，一万个 job 大约只发 100 条；完成后会发出 `hibira-batch-finished` 事件。
- `<x-hibira-connection-status />`：显示即时连接状态的小圆点。
- `<livewire:hibira-chat conversation="..." />`：基于 Hibira Chat API 的聊天室，消息会保存，有即时消息、正在输入和已读；只有对话成员能看到。用 `Hibira::chat()->syncMembers()` 建立对话和成员，消息经由你的应用发送，发送者名称由应用决定。需要 hibira-io/laravel 0.8 和 pusher-js 7.1 以上。设 `HIBIRA_CHAT_DRIVER=local`（hibira-io/laravel 0.9）后，消息改存你自己的数据库，Hibira 只送提示（seq/rev），不经过 Chat API。

先装 `hibira-io/laravel`，运行 `php artisan hibira:install` 设置 Echo，batch 进度条需要 queue worker。文字支持 7 种语言。
