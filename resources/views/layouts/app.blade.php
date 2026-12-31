@php
    $currentRoute = request()->route()->getName();
    $signedInMember = \App\Support\NostrAuth::user()?->getPleb();
    $unreadMessages = $signedInMember instanceof \App\Models\EinundzwanzigPleb
        ? app(\App\Services\Dm\DirectMessageInbox::class)->unreadCount($signedInMember)
        : 0;
@endphp

    <!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    @hasSection('meta')
        @yield('meta')
    @else
        {!! seo($SEOData ?? null) !!}
    @endif
    <title>{{ $title ?? 'Page Title' }}</title>
    @googlefonts
    {{-- Seiteneigene Skripte, die VOR app.js laufen muessen. app.js startet
         Alpine; wer eine Alpine-Komponente bereitstellt, muss sie vorher
         registriert haben, sonst verarbeitet Alpine das x-data-Element
         erfolglos und die Komponente greift nie. --}}
    @stack('head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance
</head>
<body class="min-h-screen bg-bg-page antialiased">
<flux:sidebar sticky stashable
              aria-label="Hauptnavigation"
              class="w-72 border-e border-border-default bg-bg-surface">
    <flux:sidebar.toggle class="lg:hidden" icon="x-mark" aria-label="Menü schließen"/>

    <flux:sidebar.header>
        <flux:sidebar.brand href="/" name="EINUNDZWANZIG">
            <img src="{{ asset('einundzwanzig-alpha.jpg') }}" alt="Logo" class="h-6 w-6">
        </flux:sidebar.brand>
    </flux:sidebar.header>

    @if(\App\Support\NostrAuth::check())
        <flux:navlist variant="outline">
            <flux:navlist.group heading="Mitgliedsbereich" class="grid">
                <flux:navlist.item icon="identification" :href="route('association.profile')"
                                   :current="request()->routeIs('association.profile')"
                                   wire:navigate>Meine Mitgliedschaft</flux:navlist.item>
                <flux:navlist.item icon="rss" :href="route('association.news')"
                                   :current="request()->routeIs('association.news')"
                                   wire:navigate>News</flux:navlist.item>
                <flux:navlist.item icon="gift" :href="route('association.benefits')"
                                   :current="request()->routeIs('association.benefits')"
                                   wire:navigate>Vorteile</flux:navlist.item>
                <flux:navlist.item icon="heart" :href="route('association.projectSupport')"
                                   :current="request()->routeIs('association.projectSupport*')"
                                   wire:navigate>Projekt-Unterstützungen</flux:navlist.item>
                <flux:navlist.item icon="light-bulb" :href="route('association.proposals.index')"
                                   :current="request()->routeIs('association.proposals.*')"
                                   wire:navigate>{{ __('Vorschläge') }}</flux:navlist.item>
                <flux:navlist.item icon="hand-raised" :href="route('association.election')"
                                   :current="request()->routeIs('association.election')"
                                   wire:navigate>{{ __('Wahl') }}</flux:navlist.item>
                {{-- association.messages updates the badge in place when a message is opened. --}}
                <flux:navlist.item icon="envelope" :href="route('association.messages')"
                                   :current="request()->routeIs('association.messages')"
                                   :badge="$unreadMessages > 0 ? (string) $unreadMessages : null"
                                   data-inbox-link
                                   wire:navigate>{{ __('Nachrichten') }}</flux:navlist.item>
            </flux:navlist.group>

            <flux:navlist.group heading="Admin" class="grid">
                <flux:navlist.item icon="users" :href="route('association.members.admin')"
                                   :current="request()->routeIs('association.members.admin')"
                                   wire:navigate>Mitglieder</flux:navlist.item>
                @if (\App\Support\NostrAuth::user()?->getPleb()?->isBoardMember())
                    <flux:navlist.item icon="check-badge" :href="route('association.election.admin')"
                                       :current="request()->routeIs('association.election.admin')"
                                       wire:navigate>{{ __('Wahl leiten') }}</flux:navlist.item>
                    <flux:navlist.item icon="paper-airplane" :href="route('association.messages.admin')"
                                       :current="request()->routeIs('association.messages.admin')"
                                       wire:navigate>{{ __('Nachrichten an Mitglieder') }}</flux:navlist.item>
                    @php
                        $boardInboxUnread = \App\Models\DmInboxMessage::query()->where('direction', \App\Models\DmInboxMessage::IN)->whereNull('read_at')->count();
                    @endphp
                    <flux:navlist.item icon="inbox" :href="route('association.messages.inbox')"
                                       :current="request()->routeIs('association.messages.inbox')"
                                       :badge="$boardInboxUnread > 0 ? $boardInboxUnread : null"
                                       wire:navigate>{{ __('Posteingang Vorstand') }}</flux:navlist.item>
                @endif
            </flux:navlist.group>
        </flux:navlist>
    @endif

    <flux:spacer/>

    <flux:navlist variant="outline">
        <flux:navlist.group heading="Info" class="grid">
            <flux:navlist.item icon="information-circle"
                               href="https://einundzwanzig.space/kontakt/"
                               target="_blank">Impressum</flux:navlist.item>
        </flux:navlist.group>
    </flux:navlist>

    <div class="px-1.5 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))]">
        <livewire:auth-button location="sidebar"/>
    </div>
</flux:sidebar>

<flux:header class="lg:hidden bg-bg-surface">
    <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" aria-label="Menü öffnen"/>

    <flux:spacer/>

    <flux:brand href="/" name="EINUNDZWANZIG">
        <img src="{{ asset('einundzwanzig-alpha.jpg') }}" alt="Logo" class="h-6 w-6">
    </flux:brand>
</flux:header>

<flux:main>
    @if($signedInMember?->needsRenewalReminder())
        <aside aria-labelledby="renewal-title" x-data x-on:membership-paid.window="$el.remove()"
               class="mx-auto mb-8 flex max-w-5xl flex-col gap-4 rounded-lg border-2 border-warning bg-warning/10 p-5 sm:p-8 lg:flex-row lg:items-center lg:justify-between">
            <div class="max-w-prose">
                <h2 id="renewal-title" class="text-2xl font-bold text-text-primary">Bitte bezahle deinen Mitgliedsbeitrag für 2027</h2>
                <p class="mt-2 text-lg text-text-primary">
                    Dein Beitrag für 2026 sichert dir deine Vorteile noch bis zum <strong>31. März 2027</strong>.
                    Ohne Zahlung für 2027 verlierst du ab dem 1. April deine Mitgliedsvorteile, einschließlich deiner NIP-05-Adresse.
                </p>
            </div>
            <a href="{{ route('association.profile') }}#membership-fee"
               class="inline-flex min-h-12 shrink-0 items-center justify-center rounded-lg bg-warning px-6 py-3 text-lg font-bold text-black hover:underline">
                Beitrag jetzt bezahlen
            </a>
        </aside>
    @endif
    {{ $slot }}
</flux:main>

@persist('toast')
<flux:toast/>
@endpersist

@fluxScripts
@livewireScriptConfig
<script>
    if (!localStorage.getItem('flux.appearance')) {
        localStorage.setItem('flux.appearance', 'dark');
    }
    window.wnjParams = {
        position: 'bottom',
        accent: 'orange',
        startHidden: false,
        compactMode: false,
        disableOverflowFix: false,
    }
</script>
@include('partials.wnj-nsec-guard')
{{-- defer: the 187 KB vendor file no longer holds up parsing. It still runs
     after the inline guard above and before DOMContentLoaded, which is all
     the guard relies on. It now runs AFTER app.js (a module script, deferred
     as well and earlier in the document), so nothing in app.js may read
     window.nostr while it loads; today only click handlers do. --}}
<script src="{{ asset('dist/window.nostr.min.js.js') }}" defer></script>
</body>
</html>
