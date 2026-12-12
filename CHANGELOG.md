# Changelog

## 0.3.0

- `<livewire:hibira-chat>` also runs on the customer-managed driver
  (`HIBIRA_CHAT_DRIVER=local`, `hibira-io/laravel` 0.9): history, sending,
  read receipts and typing use your own database and `/api/chat` routes;
  Hibira carries only `{seq, rev}` hints on `private-chat.{id}`. Sends carry
  a `client_id`, so a retried send is stored once.
- Accepts `hibira-io/laravel` 0.8 or 0.9.

## 0.2.0

- `<livewire:hibira-chat conversation="..." />`: a Hibira Chat API room with
  saved history, earlier messages on request, live messages, typing and
  "Seen". Only members see it. Messages are sent through your app under the
  user's name; history and read receipts use a short-lived token for that
  one conversation. Texts in all 7 languages.
- Needs `hibira-io/laravel` 0.8 (Chat API client).

## 0.1.0

- `<x-hibira-whos-here />`: live avatars of the signed-in people on a page or room.
- `<livewire:hibira-batch-progress :batch="$id" />`: job batch progress
  without `wire:poll`, broadcast after each batched job when the percentage,
  failures or finished state change; `hibira-batch-finished` event.
- `<x-hibira-connection-status />`: realtime connection light.
- Texts in en, ja, ko, zh_TW, zh_CN, th, vi.
