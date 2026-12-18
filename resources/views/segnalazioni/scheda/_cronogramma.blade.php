{{-- "Com'è andata finora": barra del tempo da Support/Segnalazioni/Cronogramma (posizioni già in %). --}}
@php
    $c = $cronogramma ?? null;
    $pct = fn (float $v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.').'%';
    $etichettaAria = fn (string $f) => str_replace("\n", '; ', $f);
    $righe = fn (string $f) => preg_split('/ · |\n/', $f);
    // Fumetto ancorato al bordo vicino, così non esce dalla scheda.
    $lato = fn (float $centro) => $centro > 70 ? 'pa-crono-fumetto-destra' : ($centro < 30 ? 'pa-crono-fumetto-sinistra' : '');
@endphp
@if($c)
    <section class="pa-card p-4 sm:p-5 flex flex-col gap-3" aria-labelledby="crono-titolo">
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <h2 id="crono-titolo" class="m-0 text-sm font-semibold uppercase tracking-wider text-[var(--slate-600)]">Com'è andata finora</h2>
            @if($c['riassunto'])
                <p class="m-0 text-sm text-[var(--slate-700)]">{{ $c['riassunto'] }}</p>
            @endif
        </div>

        @php $piani = 1 + max(array_map(fn ($b) => $b['piano'], $c['bandiere'] ?: [['piano' => 0]])); @endphp
        <div class="pa-crono" style="--piani: {{ $piani }}">
            <div class="pa-crono-barra">
                @foreach($c['tratti'] as $tratto)
                    <div class="pa-crono-tratto pa-crono-{{ $tratto['classe'] }}" tabindex="0"
                         style="left: {{ $pct($tratto['sinistra']) }}; width: {{ $pct($tratto['larghezza']) }}"
                         aria-label="{{ $etichettaAria($tratto['fumetto']) }}">
                        <span class="pa-crono-scritta {{ $tratto['iniziali'] ? 'pa-crono-scritta-iniziali' : '' }}" aria-hidden="true">
                            <span class="pa-crono-cosa">{{ $tratto['cosa'] }}</span>
                            @if($tratto['scritta'])<span class="pa-crono-chi">{{ $tratto['scritta'] }}</span>@endif
                        </span>
                        <span class="pa-crono-fumetto {{ $lato($tratto['sinistra'] + $tratto['larghezza'] / 2) }}" aria-hidden="true">
                            <span class="pa-crono-voce">
                                @foreach($righe($tratto['fumetto']) as $i => $riga)
                                    @if($i === 0)<strong>{{ $riga }}</strong>@else<span>{{ $riga }}</span>@endif
                                @endforeach
                            </span>
                        </span>
                    </div>
                @endforeach

                @if($c['resto'])
                    <div class="pa-crono-resto" style="left: {{ $pct($c['resto']['sinistra']) }}; width: {{ $pct($c['resto']['larghezza']) }}">
                        <span>{{ $c['resto']['testo'] }}</span>
                    </div>
                @endif
                @if($c['superata_da'] !== null)
                    <div class="pa-crono-superata" style="left: {{ $pct($c['superata_da']) }}; width: {{ $pct(max(0, $c['fine_reale'] - $c['superata_da'])) }}" aria-hidden="true"></div>
                @endif

                {{-- Eventi singoli: bandierina con il testo, asta fino in fondo alla barra. --}}
                @foreach($c['bandiere'] as $b)
                    <div class="pa-crono-bandiera pa-crono-b-{{ $b['tipo'] }} pa-crono-verso-{{ $b['verso'] }}" style="left: {{ $pct($b['posizione']) }}; --piano: {{ $b['piano'] }}">
                        <span>{{ $b['testo'] }}</span>
                    </div>
                @endforeach

                @php $icone = ['scuola' => 'fa-school', 'risposta' => 'fa-reply', 'nota' => 'fa-note-sticky', 'lavoro' => 'fa-helmet-safety',
                    'richiesta' => 'fa-question', 'risegnalata' => 'fa-bell', 'pausa' => 'fa-pause', 'avviso' => 'fa-envelope',
                    'foto' => 'fa-camera', 'file' => 'fa-paperclip']; @endphp
                @foreach($c['marcatori'] as $m)
                    <div class="pa-crono-marcatore pa-crono-m-{{ $m['tipo'] }} {{ ($m['riga'] ?? 0) ? 'pa-crono-riga-2' : '' }} {{ ($m['sotto'] ?? false) ? 'pa-crono-sotto' : '' }}" tabindex="0" style="left: {{ $pct($m['posizione']) }}"
                         aria-label="{{ $etichettaAria($m['fumetto']) }}">
                        <span aria-hidden="true"><i class="fas {{ $icone[$m['tipo']] ?? 'fa-circle' }}"></i></span>
                        @if($m['quanti'] > 1)<span class="pa-crono-quanti" aria-hidden="true">{{ $m['quanti'] }}</span>@endif
                        <span class="pa-crono-fumetto pa-crono-fumetto-voci {{ $lato($m['posizione']) }}" aria-hidden="true">
                            @foreach($m['voci'] as $voce)
                                <span class="pa-crono-voce">
                                    <strong>{{ $voce['titolo'] }}</strong>
                                    <small>{{ $voce['quando'] }}</small>
                                    @if($voce['testo'])<span class="pa-crono-voce-testo">{{ $voce['testo'] }}</span>@endif
                                    @if($voce['foto'])<img src="{{ $voce['foto'] }}" alt="" loading="lazy">@endif
                                </span>
                            @endforeach
                        </span>
                    </div>
                @endforeach
            </div>

            @if($c['eventi'])
                <div class="pa-crono-eventi" aria-hidden="true">
                    @foreach($c['eventi'] as $evento)
                        <span class="{{ $evento['posizione'] > 97 ? 'pa-crono-evento-destra' : ($evento['posizione'] < 3 ? 'pa-crono-evento-sinistra' : '') }}" style="left: {{ $pct($evento['posizione']) }}">{{ $evento['testo'] }}</span>
                    @endforeach
                </div>
            @endif

            @if($c['mesi'])
                <div class="pa-crono-mesi" aria-hidden="true">
                    @foreach($c['mesi'] as $mese)
                        <span style="left: {{ $pct($mese['sinistra']) }}; width: {{ $pct($mese['larghezza']) }}">{{ $mese['nome'] }}</span>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
@endif
