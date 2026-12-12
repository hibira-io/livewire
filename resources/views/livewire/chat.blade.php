<div class="hibira-chat" style="font: inherit;">
@if (! $state['member'])
    <div role="status" style="padding:1rem;border-radius:.75rem;border:1px solid color-mix(in srgb, currentColor 15%, transparent);font-size:.875rem;opacity:.8;">
        {{ __('hibira-livewire::chat.'.($state['error'] ?? 'not_member')) }}
    </div>
@else
<div
    wire:ignore
    x-data="{
        conv: @js($room['id']),
        endpoint: @js($endpoint),
        token: @js($token),
        local: @js($local),
        channel: @js($channel),
        rev: @js($rev),
        csrf: @js($csrf),
        me: @js($me),
        limit: @js($limit),
        messages: @js($messages),
        reads: @js($reads),
        names: {},
        typing: {},
        draft: '',
        sending: false,
        failed: false,
        ended: false,
        hasEarlier: true,
        typedAt: 0,
        handlers: {},
        init() {
            this.messages.forEach((m) => this.remember(m));
            this.hasEarlier = this.messages.length > 0 && this.messages[0].seq > 1;
            this.$nextTick(() => this.bottom());
            this.markRead();
            const pusher = window.Echo && window.Echo.connector && window.Echo.connector.pusher;
            if (this.local) return this.listenLocal(pusher);
            this.renew();
            if (! pusher || ! pusher.user) return;
            this.pusher = pusher;
            const wire = $wire;
            pusher.config.userAuthenticator = (params, done) => wire.signIn(params.socketId).then((a) => done(null, a), (e) => done(e instanceof Error ? e : new Error('sign-in failed'), null));
            const mine = (e) => e && e.conversation_id === this.conv;
            this.handlers = {
                'chat.message': (e) => { if (mine(e)) { this.add(e.message); delete this.typing[e.message.sender] } },
                'chat.message_updated': (e) => { if (mine(e)) this.add(e.message, true) },
                'chat.typing': (e) => { if (mine(e)) this.setTyping(e.user_id, e.typing !== false) },
                'chat.read': (e) => { if (mine(e)) this.reads[e.user_id] = Math.max(this.reads[e.user_id] || 0, e.read_seq) },
                'chat.left': (e) => { if (mine(e)) this.ended = true },
                'chat.deleted': (e) => { if (mine(e)) this.ended = true },
            };
            Object.entries(this.handlers).forEach(([name, fn]) => pusher.user.bind(name, fn));
            if (! window.__hibiraChatSignedIn) { window.__hibiraChatSignedIn = true; pusher.signin() }
            // Messages sent while the connection was down.
            this.onState = ({ current }) => { if (current === 'connected') this.catchUp() };
            pusher.connection.bind('state_change', this.onState);
        },
        // Your own database (HIBIRA_CHAT_DRIVER=local): Hibira sends only
        // hints such as {seq, rev} on private-chat.{id}; the page then loads
        // what changed from your app's chat routes.
        listenLocal(pusher) {
            if (! pusher) return;
            this.pusher = pusher;
            this.sub = pusher.subscribe(this.channel);
            const refresh = () => this.catchUp();
            this.handlers = {
                'message': refresh,
                'message.updated': refresh,
                'message.deleted': refresh,
                'reaction': refresh,
                'typing': (e) => { if (e && e.from) this.setTyping(e.from, true) },
                'read': (e) => { if (e && e.user) this.reads[e.user] = Math.max(this.reads[e.user] || 0, e.seq || 0) },
                'member.removed': (e) => { if (e && String(e.user) === String(this.me)) this.ended = true },
                'pusher:subscription_succeeded': refresh,
            };
            Object.entries(this.handlers).forEach(([name, fn]) => this.sub.bind(name, fn));
            this.onState = ({ current }) => { if (current === 'connected') this.catchUp() };
            pusher.connection.bind('state_change', this.onState);
        },
        destroy() {
            clearTimeout(this.renewTimer);
            if (! this.pusher) return;
            if (this.local) {
                Object.entries(this.handlers).forEach(([name, fn]) => this.sub.unbind(name, fn));
                this.pusher.connection.unbind('state_change', this.onState);
                return;
            }
            Object.entries(this.handlers).forEach(([name, fn]) => this.pusher.user.unbind(name, fn));
            this.pusher.connection.unbind('state_change', this.onState);
        },
        renew() {
            if (this.local) return;
            const wait = Math.max(60, this.token.expires_at - Math.floor(Date.now() / 1000) - 300) * 1000;
            this.renewTimer = setTimeout(() => $wire.token().then((t) => { this.token = t; this.renew() }, () => this.renew()), wait);
        },
        async api(method, path, body) {
            const headers = this.local
                ? { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': this.csrf }
                : { Authorization: 'Bearer ' + this.token.token, 'Content-Type': 'application/json' };
            const res = await fetch(this.endpoint + path, {
                method,
                headers,
                credentials: 'same-origin',
                body: body ? JSON.stringify(body) : undefined,
            });
            if (res.status === 403 || res.status === 404) this.ended = true;
            if (! res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
        },
        get lastSeq() { return this.messages.length ? this.messages[this.messages.length - 1].seq : 0 },
        remember(m) { if (m.sender && m.name) this.names[m.sender] = m.name },
        add(m, updated) {
            if (! m) return;
            this.remember(m);
            const i = this.messages.findIndex((x) => x.seq === m.seq);
            if (i >= 0) { this.messages[i] = m; return }
            if (updated) return;
            const stick = this.nearBottom();
            this.messages.push(m);
            this.messages.sort((a, b) => a.seq - b.seq);
            if (stick || m.sender === this.me) this.$nextTick(() => this.bottom());
            this.markRead();
        },
        async catchUp() {
            if (this.local) return this.syncLocal();
            try {
                const r = await this.api('GET', '/messages?after=' + this.lastSeq + '&limit=200');
                (r.messages || []).forEach((m) => this.add(m));
            } catch (e) {}
        },
        async syncLocal() {
            if (this.syncing) { this.again = true; return }
            this.syncing = true;
            try {
                for (let page = 0; page < 10; page++) {
                    const r = await this.api('GET', '/messages?after=' + this.lastSeq + '&since_rev=' + this.rev + '&limit=100');
                    (r.changes || []).forEach((m) => this.add(m, true));
                    (r.messages || []).forEach((m) => { this.add(m); delete this.typing[m.sender] });
                    this.rev = Math.max(this.rev, r.rev || 0);
                    if (! r.has_more) break;
                }
            } catch (e) {}
            this.syncing = false;
            if (this.again) { this.again = false; this.syncLocal() }
        },
        async earlier() {
            const first = this.messages.length ? this.messages[0].seq : this.lastSeq + 1;
            const after = Math.max(0, first - 1 - this.limit);
            const box = this.$refs.list, from = box.scrollHeight;
            try {
                const r = await this.api('GET', '/messages?after=' + after + '&limit=' + (first - 1 - after));
                const old = (r.messages || []).filter((m) => m.seq < first);
                old.forEach((m) => this.remember(m));
                this.messages = old.concat(this.messages);
                this.hasEarlier = after > 0;
                this.$nextTick(() => { box.scrollTop = box.scrollHeight - from });
            } catch (e) {}
        },
        async send() {
            const text = this.draft.trim();
            if (! text || this.sending) return;
            this.sending = true; this.failed = false; this.draft = '';
            try {
                const id = this.local ? (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random()) : null;
                this.add(await $wire.send(text, id));
                if (! this.local) this.api('POST', '/typing', { typing: false }).catch(() => {});
                this.typedAt = 0;
            } catch (e) {
                this.failed = true; this.draft = text;
            }
            this.sending = false;
            this.$nextTick(() => this.$refs.input.focus());
        },
        typed() {
            const now = Date.now();
            if (! this.draft || now - this.typedAt < 3000) return;
            this.typedAt = now;
            this.api('POST', '/typing', { typing: true }).catch(() => {});
        },
        setTyping(id, on) {
            if (String(id) === String(this.me)) return;
            clearTimeout((this.typing[id] || {}).timer);
            if (! on) { delete this.typing[id]; return }
            this.typing[id] = { timer: setTimeout(() => { delete this.typing[id] }, 6000) };
        },
        get typingText() {
            const who = Object.keys(this.typing).map((id) => this.names[id] || @js(__('hibira-livewire::chat.someone')));
            return who.length ? @js(__('hibira-livewire::chat.typing', ['name' => ':n'])).replace(':n', who.join(', ')) : '';
        },
        markRead() {
            const last = this.lastSeq;
            if (! last || document.hidden || (this.reads[this.me] || 0) >= last) return;
            this.reads[this.me] = last;
            this.api('POST', '/read', { seq: last }).catch(() => {});
        },
        seen(m) { return Object.entries(this.reads).some(([id, seq]) => String(id) !== String(this.me) && seq >= m.seq) },
        lastMine() { for (let i = this.messages.length - 1; i >= 0; i--) if (this.messages[i].sender === this.me) return this.messages[i].seq; return 0 },
        nearBottom() { const b = this.$refs.list; return ! b || b.scrollHeight - b.scrollTop - b.clientHeight < 80 },
        bottom() { const b = this.$refs.list; if (b) b.scrollTop = b.scrollHeight },
        time(m) { try { return new Date(m.created_at).toLocaleTimeString(document.documentElement.lang || undefined, { hour: 'numeric', minute: '2-digit' }) } catch (e) { return '' } },
        newDay(i) { if (i === 0) return true; const a = new Date(this.messages[i - 1].created_at), b = new Date(this.messages[i].created_at); return a.toDateString() !== b.toDateString() },
        day(m) { try { return new Date(m.created_at).toLocaleDateString(document.documentElement.lang || undefined, { month: 'short', day: 'numeric', weekday: 'short' }) } catch (e) { return '' } },
        esc(s) { const d = document.createElement('div'); d.textContent = String(s ?? ''); return d.innerHTML.replace(/&quot;/g, '&' + '#34;') },
        // Built as HTML rather than with an x-for template, so the room also
        // works inside pages that a Vue app compiles (Vue unwraps templates).
        get html() {
            const t = { deleted: @js(__('hibira-livewire::chat.deleted')), edited: @js(__('hibira-livewire::chat.edited')), seen: @js(__('hibira-livewire::chat.seen')) };
            const mine = this.lastMine();
            return this.messages.map((m, i) => {
                let out = this.newDay(i) ? '<div style=&quot;align-self:center;margin:.5rem 0 .25rem;font-size:.6875rem;opacity:.6;&quot;>' + this.esc(this.day(m)) + '</div>' : '';
                if (m.kind === 'system') return out + '<div style=&quot;align-self:center;max-width:85%;text-align:center;font-size:.75rem;opacity:.65;padding:.125rem 0;&quot;>' + this.esc(m.text) + '</div>';
                const own = m.sender === this.me;
                const first = i === 0 || this.messages[i - 1].sender !== m.sender || this.newDay(i);
                const avatar = own ? '' : '<span title=&quot;' + this.esc(m.name) + '&quot; style=&quot;flex:none;display:inline-flex;align-items:center;justify-content:center;width:1.75rem;height:1.75rem;border-radius:9999px;font-size:.6875rem;font-weight:600;line-height:1;color:#fff;background:' + this.color(m.sender) + '&quot;>' + this.esc(this.initials(m.name)) + '</span>';
                const name = ! own && first ? '<span style=&quot;font-size:.6875rem;opacity:.7;margin:0 .5rem .125rem;&quot;>' + this.esc(m.name) + '</span>' : '';
                const body = m.deleted_at ? '<em style=&quot;opacity:.7;&quot;>' + this.esc(t.deleted) + '</em>' : this.esc(m.text);
                const bubble = '<div style=&quot;padding:.4375rem .75rem;border-radius:1rem;white-space:pre-wrap;overflow-wrap:anywhere;font-size:.875rem;line-height:1.4;' + (own ? 'background:var(--hibira-chat-accent, #3e63dd);color:#fff;border-bottom-right-radius:.25rem;' : 'background:color-mix(in srgb, currentColor 8%, transparent);border-bottom-left-radius:.25rem;') + '&quot;>' + body + '</div>';
                const meta = '<span style=&quot;font-size:.625rem;opacity:.55;margin:.125rem .5rem 0;font-variant-numeric:tabular-nums;&quot;>' + this.esc(this.time(m)) + (m.edited_at && ! m.deleted_at ? ' · ' + this.esc(t.edited) : '') + (own && m.seq === mine && this.seen(m) ? ' · ' + this.esc(t.seen) : '') + '</span>';
                return out + '<div style=&quot;display:flex;gap:.5rem;align-items:flex-end;' + (own ? 'flex-direction:row-reverse;' : '') + '&quot;>' + avatar + '<div style=&quot;max-width:75%;display:flex;flex-direction:column;align-items:' + (own ? 'flex-end' : 'flex-start') + ';&quot;>' + name + bubble + meta + '</div></div>';
            }).join('');
        },
        initials(name) { return String(name || '?').trim().split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase() },
        color(id) { let h = 0; for (const c of String(id)) h = (h * 31 + c.charCodeAt(0)) % 360; return 'hsl(' + (h * 137) % 360 + ' 55% 45%)' },
    }"
    x-on:visibilitychange.document="markRead()"
    style="display:flex;flex-direction:column;height:{{ $height }};border:1px solid color-mix(in srgb, currentColor 15%, transparent);border-radius:.75rem;overflow:hidden;"
>
    <div style="display:flex;align-items:center;gap:.5rem;padding:.625rem .875rem;border-bottom:1px solid color-mix(in srgb, currentColor 12%, transparent);font-weight:600;font-size:.9375rem;">
        <span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">{{ $title ?? ($room['name'] ?? $room['title'] ?? '') ?: $room['id'] }}</span>
        <span style="font-weight:400;font-size:.75rem;opacity:.65;">{{ trans_choice('hibira-livewire::chat.members', count($room['members'] ?? []), ['count' => count($room['members'] ?? [])]) }}</span>
    </div>

    <div x-ref="list" x-on:scroll.debounce.150ms="if (nearBottom()) markRead()" role="log" aria-live="polite" style="flex:1;overflow-y:auto;padding:.75rem .875rem;display:flex;flex-direction:column;gap:.375rem;">
        <button type="button" x-show="hasEarlier" x-cloak x-on:click="earlier()" style="align-self:center;margin-bottom:.5rem;padding:.25rem .75rem;border:1px solid color-mix(in srgb, currentColor 20%, transparent);border-radius:9999px;background:transparent;color:inherit;font:inherit;font-size:.75rem;cursor:pointer;">{{ __('hibira-livewire::chat.earlier') }}</button>
        <p x-show="! messages.length" x-cloak style="margin:auto;font-size:.875rem;opacity:.6;">{{ __('hibira-livewire::chat.empty') }}</p>
        <div x-html="html" style="display:flex;flex-direction:column;gap:.375rem;"></div>
    </div>

    <div x-show="typingText" x-cloak x-text="typingText" style="padding:0 .875rem .25rem;font-size:.75rem;opacity:.65;"></div>
    <p x-show="ended" x-cloak role="status" style="margin:0;padding:.5rem .875rem;font-size:.8125rem;opacity:.75;border-top:1px solid color-mix(in srgb, currentColor 12%, transparent);">{{ __('hibira-livewire::chat.ended') }}</p>
    <div x-show="! ended">
    <form x-on:submit.prevent="send()" style="display:flex;gap:.5rem;align-items:flex-end;padding:.5rem .625rem;border-top:1px solid color-mix(in srgb, currentColor 12%, transparent);">
        <textarea
            x-ref="input"
            x-model="draft"
            x-on:input="typed()"
            x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); send() }"
            rows="1"
            maxlength="4000"
            placeholder="{{ __('hibira-livewire::chat.placeholder') }}"
            aria-label="{{ __('hibira-livewire::chat.placeholder') }}"
            style="display:block;flex:1;resize:none;max-height:8rem;padding:.5rem .75rem;border:1px solid color-mix(in srgb, currentColor 20%, transparent);border-radius:1.125rem;background:transparent;color:inherit;font:inherit;font-size:.875rem;line-height:1.4;outline-color:var(--hibira-chat-accent, #3e63dd);"
        ></textarea>
        <button
            type="submit"
            x-bind:disabled="sending || ! draft.trim()"
            title="{{ __('hibira-livewire::chat.send') }}"
            aria-label="{{ __('hibira-livewire::chat.send') }}"
            x-bind:style="'flex:none;display:inline-flex;align-items:center;justify-content:center;width:2.25rem;height:2.25rem;border:0;border-radius:9999px;background:var(--hibira-chat-accent, #3e63dd);color:#fff;cursor:pointer;' + (sending || ! draft.trim() ? 'opacity:.45;cursor:default;' : '')"
        >
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4Z"/></svg>
        </button>
    </form>
    </div>
    <p x-show="failed" x-cloak role="alert" style="margin:0;padding:0 .875rem .5rem;font-size:.75rem;color:#e5484d;">{{ __('hibira-livewire::chat.failed') }}</p>
</div>
@endif
</div>
