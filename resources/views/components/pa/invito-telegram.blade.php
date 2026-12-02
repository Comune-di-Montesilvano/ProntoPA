{{-- Invito a collegare Telegram in cima agli elenchi di gestori, operai e ditte (1.0.9).
     "Collega" genera il codice e apre il bot (basta premere Avvia); "Ignora" lo nasconde per 30 giorni.
     1.0.22: "Collega" è un link GET (non più form POST in nuova scheda: sul telefono dava 405) e
     sotto i 640px i pulsanti vanno a capo a tutta larghezza. --}}
@if(auth()->user()?->mostraInvitoTelegram())
    <div class="flex flex-col gap-3 rounded-lg border border-[var(--slate-200)] bg-[var(--slate-50)] px-4 py-3 sm:flex-row sm:items-center" role="note">
        <div class="flex min-w-0 flex-1 items-start gap-3 sm:items-center">
            <span class="shrink-0"><i class="fab fa-telegram text-2xl text-[#229ED9]" aria-hidden="true"></i></span>
            <div class="min-w-0 flex-1">
                <p class="m-0 text-sm font-semibold text-[var(--ink)]">Ricevi gli avvisi su Telegram</p>
                <p class="m-0 text-xs text-[var(--slate-600)]">Lavori assegnati e scadenze sul telefono, e comandi rapidi come /lista e /oggi. Si collega in un attimo: apri il bot e premi Avvia.</p>
            </div>
        </div>
        <div class="flex shrink-0 items-center gap-2">
            <x-pa.btn :href="route('profile.telegram.apri')" variant="primary" target="_blank" rel="noopener" class="flex-1 justify-center sm:flex-none">Collega Telegram</x-pa.btn>
            <form method="POST" action="{{ route('profile.telegram.ignora') }}" class="flex-1 sm:flex-none">
                @csrf
                <x-pa.btn type="submit" title="Non mostrarlo per 30 giorni" class="w-full justify-center">Ignora</x-pa.btn>
            </form>
        </div>
    </div>
@endif
