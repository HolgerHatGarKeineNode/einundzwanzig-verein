<?php

use App\Livewire\Traits\WithViewer;
use App\Services\MembershipService;
use App\Support\DisplayTime;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    use WithViewer;

    #[Locked]
    public bool $visible = false;

    public function mount(): void
    {
        $this->visible = $this->viewer()?->needsRenewalReminder() ?? false;
    }

    #[On('membership-paid')]
    public function checkRenewal(): void
    {
        $visible = $this->viewer()?->needsRenewalReminder() ?? false;

        if ($visible !== $this->visible) {
            $this->visible = $visible;
            $this->dispatch('membership-benefits-changed');
        }
    }

    /** Recheck a tab left open across midnight without polling or losing form input. */
    #[Computed]
    public function recheckInSeconds(): ?int
    {
        $now = now(DisplayTime::zone());
        $boundary = $now->toDateString() < MembershipService::RENEWAL_START
            ? MembershipService::RENEWAL_START
            : MembershipService::RENEWAL_END;
        $seconds = $now->diffInSeconds($now->copy()->setDateFrom($boundary)->startOfDay());

        return $seconds > 0 && $seconds <= 86400 ? (int) ceil($seconds) + 1 : null;
    }
}
?>

<div>
    @if($this->recheckInSeconds !== null)
        <span hidden x-data="{ timer: null, destroy() { clearTimeout(this.timer) } }"
              x-init="timer = setTimeout(() => $wire.checkRenewal(), {{ $this->recheckInSeconds * 1000 }})"></span>
    @endif
    @if($visible)
        <aside aria-labelledby="renewal-title" x-data x-on:focus.window.debounce.500ms="$wire.checkRenewal()"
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
</div>
