<x-app-layout>
    <x-slot name="header">Sedi e immobili di UtenzePA</x-slot>
    <x-slot name="actions">
        <x-pa.btn :href="route('admin.enti.index')">Enti e sedi</x-pa.btn>
    </x-slot>

    <div class="max-w-4xl space-y-4">
        <p class="mt-0 mb-4 text-sm text-[var(--slate-700)]">
            Indica in quale immobile di UtenzePA si trova ogni sede: le segnalazioni aperte sulla sede compaiono anche nella scheda dell'immobile.
            Più sedi possono stare nello stesso immobile. Le proposte vengono da vicinanza e nome: controllale, valgono solo dopo il salvataggio.
        </p>

        @if(! $configurato)
            <p class="m-0 rounded-md border border-yellow-300 bg-yellow-50 px-3 py-2 text-sm text-yellow-800">
                Il collegamento con UtenzePA non è configurato: <a class="underline" href="{{ route('admin.integrazioni') }}#utenzepa">Integrazioni</a>.
            </p>
        @elseif(! $raggiungibile)
            <p class="m-0 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">UtenzePA non risponde: riprova tra poco.</p>
        @else
            <form method="POST" action="{{ route('admin.enti.utenzepa.update') }}" class="space-y-4">
                @csrf @method('PATCH')
                @foreach($sedi->groupBy(fn ($s) => $s->istituto?->descrizione) as $ente => $gruppo)
                    <section class="pa-card p-5">
                        <h2 class="m-0 text-sm font-semibold text-[var(--ink)]">{{ $ente }}</h2>
                        @foreach($gruppo as $sede)
                            @php
                                $riga = $proposte[$sede->id_plesso];
                                $scelto = (int) ($sede->utenzepa_id ?? $riga['proposta']);
                            @endphp
                            <div class="mt-3 grid gap-1 sm:grid-cols-2 sm:items-center sm:gap-4">
                                <label for="sede-{{ $sede->id_plesso }}" class="text-sm">
                                    <span class="font-medium text-[var(--ink)]">{{ $sede->nomeLeggibile() }}</span>
                                    <span class="block text-xs text-[var(--slate-500)]">{{ $sede->dettagli() }}</span>
                                </label>
                                <div>
                                    <select id="sede-{{ $sede->id_plesso }}" name="sedi[{{ $sede->id_plesso }}]" class="pa-input">
                                        <option value="">— Nessun immobile —</option>
                                        @foreach($riga['candidati'] as $c)
                                            <option value="{{ $c['id'] }}" @selected($scelto === $c['id'])>{{ $c['etichetta'] }}</option>
                                        @endforeach
                                    </select>
                                    @if($riga['proposta'])<span class="text-xs text-amber-700">Proposta da confermare</span>@endif
                                </div>
                            </div>
                        @endforeach
                    </section>
                @endforeach
                <x-pa.btn type="submit" variant="primary">Salva gli abbinamenti</x-pa.btn>
            </form>
        @endif
    </div>
</x-app-layout>
