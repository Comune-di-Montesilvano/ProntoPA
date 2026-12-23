{{-- 1.0.33: l'operaio che ha il lavoro lo passa a un collega. --}}
@php($mio = old('_pannello') === 'passa')
<x-pa.drawer name="passa" title="Passa a un collega" :sottotitolo="'#'.$segnalazione->id_segnalazione" :aperto="$mio">
    <form method="POST" action="{{ route('segnalazioni.passa', $segnalazione) }}" class="flex flex-1 flex-col">
        @csrf
        <input type="hidden" name="_pannello" value="passa">
        <div class="flex flex-1 flex-col gap-4 px-6 py-5">
            <p class="m-0 text-sm text-[var(--slate-600)]">
                Il collega viene avvisato subito. Da quel momento il lavoro è suo e non lo vedi più tra i tuoi.
            </p>
            <div class="pa-field">
                <label for="passa-collega" class="pa-field-label">A chi lo passi</label>
                <select id="passa-collega" name="id_collega" class="pa-select" required>
                    <option value="">Scegli il collega…</option>
                    @foreach($colleghi as $collega)
                        <option value="{{ $collega->id }}" @selected($mio && (int) old('id_collega') === $collega->id)>{{ $collega->name }}</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('id_collega')" />
            </div>
            <div class="pa-field">
                <label for="passa-nota" class="pa-field-label">Nota per il collega (facoltativa)</label>
                <textarea id="passa-nota" name="nota" rows="3" maxlength="2000" class="pa-textarea">{{ $mio ? old('nota') : '' }}</textarea>
                <x-input-error :messages="$errors->get('nota')" />
            </div>
        </div>
        <footer class="flex justify-end gap-2 border-t border-[var(--slate-200)] px-6 py-4">
            <x-pa.btn x-on:click="$dispatch('apri-pannello', '')">Annulla</x-pa.btn>
            <x-pa.btn type="submit" variant="primary" size="lg">Passa il lavoro</x-pa.btn>
        </footer>
    </form>
</x-pa.drawer>
