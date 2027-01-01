@extends($adminLayout)

@section($stylesSection)
    <style>
        .s3-sync-settings { max-width: 1040px; margin: 24px auto; padding: 28px; background: #fff; border-radius: 10px; box-shadow: 0 4px 20px #16223a12; }
        .s3-sync-settings h1 { margin-top: 0; }
        .s3-sync-settings label { display: block; font-weight: 600; margin: 0 0 7px; }
        .s3-sync-settings .field { min-width: 0; }
        .s3-sync-settings form > label:not(:has(input[type="checkbox"])) { margin-top: 16px; }
        .s3-sync-settings .row { width: 100%; margin: 16px 0 0 !important; }
        .s3-sync-settings input:not([type="checkbox"]), .s3-sync-settings select { display: block; width: 100%; min-width: 0; height: 44px; box-sizing: border-box; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 6px; background-color: #fff; line-height: 1.4; }
        .s3-sync-settings .row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; align-items: start; }
        .s3-sync-settings form > label:has(input[type="checkbox"]) { display: flex; align-items: center; gap: 8px; margin: 14px 0; }
        .s3-sync-settings input[type="checkbox"] { width: 16px !important; height: 16px; flex: 0 0 16px; margin: 0; padding: 0; }
        .notice { padding: 12px 16px; background: #eff6ff; border-left: 4px solid #2563eb; margin: 16px 0; }
        .notice.error { background: #fef2f2; border-left-color: #b91c1c; }
        .success { background: #ecfdf5; border-color: #059669; }
        .muted { color: #64748b; font-size: .9rem; }
        .field-error { color: #b91c1c; font-size: .9rem; }
        .s3-sync-tabs { display: flex; gap: 8px; border-bottom: 1px solid #cbd5e1; margin: 20px 0; }
        .s3-sync-tabs a { display: block; padding: 10px 14px; color: #334155; text-decoration: none; border-bottom: 3px solid transparent; }
        .s3-sync-tabs a.active { color: #1d4ed8; border-color: #1d4ed8; font-weight: 700; }
        .s3-sync-toolbar { display: flex; justify-content: space-between; gap: 12px; align-items: center; flex-wrap: wrap; margin: 18px 0; }
        .s3-sync-progress { display: none; padding: 14px; margin: 16px 0; border-radius: 6px; background: #eff6ff; }
        .s3-sync-progress progress { display: block; width: 100%; height: 16px; margin-top: 10px; }
        button { margin-top: 20px; padding: 11px 18px; border: 0; border-radius: 6px; background: #1d4ed8; color: white; font-weight: 700; cursor: pointer; }
        @media (max-width: 640px) { .s3-sync-settings { margin: 12px; padding: 20px; } .s3-sync-settings .row { grid-template-columns: minmax(0, 1fr); gap: 14px; } }
    </style>
    @endsection

    @section($contentSection)
    <section class="s3-sync-settings">
    <h1>S3 Sync settings</h1>
    @if (session('success')) <div class="notice success">{{ session('success') }}</div> @endif
    @if (session('sync_result'))
        <div class="notice success">Caricati: {{ session('sync_result.uploaded') }} · Invariati: {{ session('sync_result.unchanged') }} · Errori: {{ session('sync_result.failed') }}</div>
    @endif
    @if (session('restore_result'))
        <div class="notice success">Ripristinati: {{ session('restore_result.restored') }} · Invariati: {{ session('restore_result.unchanged') }} · Saltati per proteggere il locale: {{ session('restore_result.skipped') }} · Errori: {{ session('restore_result.failed') }}</div>
    @endif
    @if (session('sync_error')) <div class="notice error">{{ session('sync_error') }}</div> @endif
    @if (!empty($syncInventoryError)) <div class="notice error">{{ $syncInventoryError }}</div> @endif

    <nav class="s3-sync-tabs" aria-label="S3 Sync sections">
        <a href="{{ route('s3-sync.settings.index', ['tab' => 'settings']) }}" class="{{ in_array(request('tab', 'settings'), ['settings', ''], true) ? 'active' : '' }}">Impostazioni</a>
        @if ($destinationConfigured)
            <a href="{{ route('s3-sync.settings.index', ['tab' => 'sync']) }}" class="{{ request('tab') === 'sync' ? 'active' : '' }}">Gestisci sync</a>
        @endif
        <a href="{{ route('s3-sync.settings.index', ['tab' => 'info']) }}" class="{{ request('tab') === 'info' ? 'active' : '' }}">Informazioni</a>
    </nav>

    @if (request('tab') === 'sync' && $destinationConfigured)
        <h2>Stato della sincronizzazione</h2>
        <p>Disco locale: <strong>{{ $settings->source_disk }}</strong></p>
        @if ($syncGlobalFileCounts)
            <div class="row" aria-label="Riepilogo globale file">
                <div class="notice"><strong>Disco locale</strong><br>{{ number_format($syncGlobalFileCounts['local']) }} file</div>
                <div class="notice"><strong>Bucket (prefisso {{ $settings->root ?: '/' }})</strong><br>{{ number_format($syncGlobalFileCounts['bucket']) }} oggetti</div>
            </div>
            <p class="muted">Conteggi aggiornati in background il {{ \Illuminate\Support\Carbon::createFromTimestamp($syncGlobalFileCounts['generated_at'])->format('d/m/Y H:i') }}.</p>
        @else
            <div class="notice">Conteggio globale di locale e bucket in aggiornamento in background; la pagina non attende la scansione completa.</div>
        @endif
        <p class="muted">I conteggi indicano il numero totale di file locali e oggetti nel bucket; non sono un confronto uno-a-uno dei contenuti. Il sync bulk verifica la presenza degli oggetti remoti e carica quelli mancanti. Gli oggetti remoti non vengono eliminati.</p>

        <div class="s3-sync-toolbar">
            <form method="POST" action="{{ route('s3-sync.settings.sync-unsynced') }}" onsubmit="return confirm('Sincronizzare tutti i file locali non allineati? Le copie remote diverse verranno aggiornate con il contenuto locale.');">
                @csrf
                <button type="submit">Verifica e sincronizza i media mancanti</button>
            </form>
        </div>

        <h3>Controlla un file</h3>
        <p class="muted">Inserisci il percorso relativo completo del file, ad esempio media/prodotto/foto.jpg. Il controllo verifica solo quel percorso e non scansiona il disco.</p>
        <form method="GET" action="{{ route('s3-sync.settings.index') }}">
            <input type="hidden" name="tab" value="sync">
            <label for="s3-sync-file-search">Percorso file</label>
            <input id="s3-sync-file-search" type="search" name="file" value="{{ $syncSearchPath }}" placeholder="media/percorso/nome-file.jpg" required maxlength="2048">
            <button type="submit">Verifica file</button>
        </form>

        @if ($syncSearchResult)
            <div class="notice">
                <strong>{{ $syncSearchResult['path'] }}</strong><br>
                Stato: <strong>{{ $syncSearchResult['status'] }}</strong><br>
                Locale: {{ $syncSearchResult['local_size'] === null ? 'assente' : 'presente (' . number_format($syncSearchResult['local_size']) . ' B)' }}<br>
                Bucket: {{ $syncSearchResult['remote_size'] === null ? 'assente' : 'presente (' . number_format($syncSearchResult['remote_size']) . ' B)' }}
            </div>
            @if ($syncSearchResult['local_size'] !== null)
                <form method="POST" action="{{ route('s3-sync.settings.sync') }}" onsubmit="return confirm('Caricare o aggiornare questo file nel bucket?');">
                    @csrf
                    <input type="hidden" name="files[]" value="{{ $syncSearchResult['path'] }}">
                    <input type="hidden" name="confirm" value="1">
                    <button type="submit">Carica/aggiorna nel bucket</button>
                </form>
            @endif
            @if ($syncSearchResult['remote_size'] !== null)
                <form method="POST" action="{{ route('s3-sync.settings.restore') }}" onsubmit="return confirm('Ripristinare questo file dal bucket? I file locali diversi non verranno sovrascritti.');">
                    @csrf
                    <input type="hidden" name="files[]" value="{{ $syncSearchResult['path'] }}">
                    <input type="hidden" name="confirm" value="1">
                    <button type="submit">Ripristina dal bucket</button>
                </form>
            @endif
        @endif

        @if (request('operation'))
            <div class="s3-sync-progress" id="s3-sync-progress" data-url="{{ route('s3-sync.settings.sync-progress', ['operation' => request('operation')]) }}" style="display:block">
                <strong id="s3-sync-progress-label">Avvio sincronizzazione…</strong>
                <progress id="s3-sync-progress-bar" max="100" value="0"></progress>
            </div>
        @endif

        <script>
            (() => {
                const progress = document.getElementById('s3-sync-progress');
                if (!progress) return;
                const label = document.getElementById('s3-sync-progress-label');
                const bar = document.getElementById('s3-sync-progress-bar');
                const poll = async () => {
                    try {
                        const response = await fetch(progress.dataset.url, { headers: { 'Accept': 'application/json' } });
                        if (!response.ok) throw new Error('status');
                        const state = await response.json();
                        if (state.total) {
                            bar.max = state.total;
                            bar.value = Math.min(state.processed, state.total);
                        } else {
                            bar.removeAttribute('value');
                        }
                        label.textContent = state.status === 'completed'
                            ? `Completato: ${state.processed} elaborati, ${state.uploaded} caricati, ${state.unchanged} invariati, ${state.failed} errori.`
                            : state.status === 'failed'
                                ? (state.message || 'Sincronizzazione non completata.')
                                : `${state.status === 'queued' ? 'In coda' : 'In corso'}: ${state.processed} elaborati, ${state.discovered || 0} individuati${state.total ? `/${state.total} attesi` : ''} · ${state.uploaded} caricati · ${state.unchanged} invariati · ${state.failed} errori`;
                        if (state.status === 'completed' || state.status === 'failed') return;
                        window.setTimeout(poll, 1200);
                    } catch (_) {
                        label.textContent = 'Stato temporaneamente non disponibile; la sincronizzazione può continuare in coda.';
                        window.setTimeout(poll, 3000);
                    }
                };
                poll();
            })();
        </script>
    @elseif (request('tab') === 'info')
        <h2>Come funziona S3 Sync</h2>
        <div class="notice">
            <strong>I file continuano a essere serviti dallo storage locale.</strong>
            Il bucket S3 è una copia di backup: il package non sposta il serving su S3 e non modifica gli URL locali.
        </div>

        <h3>Sincronizzazione automatica</h3>
        <ol>
            <li>Il package avvolge automaticamente <code>{{ $wrappedLocalDisk ?: 'il disco locale configurato' }}</code> mantenendo lo stesso nome <code>{{ $trackedDisk }}</code>.</li>
            <li>I plugin che usano già quel disco tramite Laravel Storage non richiedono modifiche: le loro operazioni passano dal wrapper.</li>
            <li>Le scritture, copie e spostamenti effettuati tramite il disco tracciato accodano un upload o aggiornamento verso il bucket.</li>
            <li>Avvia un queue worker Laravel per elaborare i job e ritentare gli errori temporanei.</li>
        </ol>
        <p class="muted">Le scritture dirette con PHP, shell o attraverso il disco locale sottostante non vengono intercettate. Usa Analisi/Upload per riconciliarle.</p>

        <h3>Cancellazioni e recupero</h3>
        <ul>
            <li>Una cancellazione intenzionale eseguita tramite il disco tracciato viene propagata al bucket. Usalo solo nei flussi applicativi in cui la cancellazione è autorizzata.</li>
            <li>Se un file scompare localmente senza passare dal disco tracciato, la copia nel bucket resta: l'inventario non deduce mai cancellazioni remote.</li>
            <li>Un file presente solo nel bucket può essere ripristinato dalla scheda “Gestisci sync”. Il ripristino non sovrascrive un file locale diverso.</li>
        </ul>

        <h3>Primo avvio</h3>
        <p>La sincronizzazione automatica vale per le nuove operazioni effettuate sul disco tracciato. Per i file già presenti prima della configurazione, usa <strong>Gestisci sync</strong> o il comando <code>php artisan s3-sync:upload --all</code>.</p>
    @else
        @if (!$destinationConfigured)
            <div class="notice">La scheda “Gestisci sync” apparirà quando avrai salvato bucket, regione e credenziali e installato l’adapter S3 (league/flysystem-aws-s3-v3). Il package crea e usa automaticamente il disco tracciato.</div>
        @endif
        <div class="notice">Le credenziali sono cifrate nel database e non vengono mostrate.</div>

        <form method="POST" action="{{ route('s3-sync.settings.update') }}" autocomplete="off">
        @csrf
        @method('PUT')
        <div class="notice">
            Disco tracciato: <strong>{{ $trackedDisk }}</strong> · Storage locale avvolto: <strong>{{ $wrappedLocalDisk ?: 'non configurato' }}</strong>
            <p class="muted">Creato automaticamente dal package. Il serving e il percorso dei file restano quelli dello storage locale.</p>
            @unless ($trackedDiskReady)
                <p class="field-error">Wrapper non attivo: seleziona un disco configurato con driver local e salva nuovamente le impostazioni.</p>
            @endunless
        </div>

        <label for="source_disk">Disco locale da sincronizzare</label>
        <select id="source_disk" name="source_disk" required>
            @foreach ($localDisks as $diskName => $diskLabel)
                <option value="{{ $diskName }}" @selected(old('source_disk', $selectedSourceDisk) === $diskName)>{{ $diskLabel }}</option>
            @endforeach
        </select>
        @error('source_disk') <div class="field-error">{{ $message }}</div> @enderror
        <p class="muted">La scelta viene applicata alle chiamate Laravel Storage sul disco selezionato. Scegli il disco locale usato dai plugin per salvare i media.</p>

        <label for="driver">Provider</label>
        <select id="driver" name="driver"><option value="s3">S3 / S3-compatible</option></select>

        <div class="row">
            <div class="field"><label for="region">Regione</label><input id="region" name="region" value="{{ old('region', $settings->region ?? '') }}"></div>
            <div class="field"><label for="bucket">Bucket</label><input id="bucket" name="bucket" value="{{ old('bucket', $settings->bucket ?? '') }}"></div>
        </div>
        @error('region') <div class="field-error">{{ $message }}</div> @enderror
        @error('bucket') <div class="field-error">{{ $message }}</div> @enderror

        <label for="endpoint">Endpoint (facoltativo per AWS)</label>
        <input type="url" id="endpoint" name="endpoint" value="{{ old('endpoint', $settings->endpoint ?? '') }}" placeholder="https://...">
        @error('endpoint') <div class="field-error">{{ $message }}</div> @enderror

        <div class="row">
            <div class="field"><label for="key">Access key</label><input type="password" id="key" name="key" value="" autocomplete="new-password" placeholder="{{ $credentialsConfigured ? 'Configurata; lascia vuoto per mantenerla' : 'Inserisci access key' }}">@error('key') <div class="field-error">{{ $message }}</div> @enderror</div>
            <div class="field"><label for="secret">Secret key</label><input type="password" id="secret" name="secret" value="" autocomplete="new-password" placeholder="{{ $credentialsConfigured ? 'Configurata; lascia vuoto per mantenerla' : 'Inserisci secret key' }}">@error('secret') <div class="field-error">{{ $message }}</div> @enderror</div>
        </div>
        <p class="muted">Lascia vuoti i campi per mantenere le credenziali correnti.</p>

        <label for="root">Prefisso destinazione</label>
        <input id="root" name="root" value="{{ old('root', $settings->root ?? '') }}">
        @error('root') <div class="field-error">{{ $message }}</div> @enderror

        <label><input type="checkbox" name="use_path_style_endpoint" value="1" @checked(old('use_path_style_endpoint', $settings->use_path_style_endpoint ?? false)) style="width:auto"> Usa path-style endpoint</label>
        @if ($credentialsConfigured)
            <label><input type="checkbox" name="clear_credentials" value="1" style="width:auto"> Rimuovi le credenziali salvate</label>
        @endif
        <button type="submit">Salva impostazioni</button>
        </form>
    @endif
</section>
@endsection
