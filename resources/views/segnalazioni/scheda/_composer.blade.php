{{-- Campo unico per scrivere. Il comune sceglie chi la vede; ditta e segnalante scrivono sempre al comune. --}}
@php
    $comune = $lettura === 'gestore';
    $mime = \App\Models\Impostazione::get('allegati_mime_consentiti', 'image/jpeg,image/png');
@endphp
<form id="scrivi" method="POST" action="{{ route('segnalazioni.nota', $segnalazione->id_segnalazione) }}"
      class="flex flex-col gap-3" x-data="{ foto: 0 }" x-on:foto-cambiate="foto = $event.detail">
    @csrf
    <label for="testo-nota" class="sr-only">{{ $comune ? 'Scrivi una nota' : 'Scrivi al comune' }}</label>
    <textarea id="testo-nota" name="testo" rows="3" maxlength="2000" required class="pa-textarea"
              placeholder="{{ $comune ? 'Scrivi una nota…' : 'Vuoi aggiungere qualcosa?' }}">{{ old('_pannello') ? '' : old('testo') }}</textarea>
    <x-input-error :messages="$errors->get('testo')" />
    <x-input-error :messages="array_merge($errors->get('allegati'), $errors->get('allegati.*'))" />
    <x-pa.foto id="nota-foto" :mime="$mime" />

    @if($comune)
        {{-- 1.0.23: il pulsante premuto è la destinazione (niente selettore da ricordare). --}}
        <div class="flex flex-wrap items-center justify-end gap-2">
            <x-pa.btn type="submit" name="destinazione" value="comune" size="sm" class="flex-1 justify-center sm:flex-none">
                <span aria-hidden="true"><i class="fas fa-lock"></i></span> Nota interna
            </x-pa.btn>
            @if(\App\Services\Segnalazioni\Incaricato::dittaAttiva($segnalazione))
                <x-pa.btn type="submit" name="destinazione" value="ditta" size="sm" class="flex-1 justify-center sm:flex-none">
                    <span aria-hidden="true"><i class="fas fa-paper-plane"></i></span> Invia alla ditta
                </x-pa.btn>
            @endif
            <x-pa.btn type="submit" name="destinazione" value="web" variant="primary" size="sm" class="flex-1 justify-center sm:flex-none">
                <span aria-hidden="true"><i class="fas fa-paper-plane"></i></span> {{ $segnalazione->utente?->isSpid() ? 'Invia alla scuola' : 'Invia a chi ha segnalato' }}
            </x-pa.btn>
        </div>
        <p class="pa-field-help m-0 text-right">La nota interna la legge solo il comune. «Invia»: parte subito un'email.</p>
    @else
        <div class="flex flex-wrap items-center gap-3">
            <x-pa.btn type="submit" variant="primary" size="sm" class="ml-auto">Invia al comune</x-pa.btn>
        </div>
    @endif
    @if($comune)
        {{-- Gli allegati non hanno una visibilità propria: la scelta qui sopra vale solo per il testo. --}}
        <p class="pa-field-help m-0" :class="foto ? 'pa-testo-amber font-semibold' : ''">
            Gli allegati li vede chiunque apra la segnalazione, anche se la nota è solo per il comune.
        </p>
    @endif
</form>
