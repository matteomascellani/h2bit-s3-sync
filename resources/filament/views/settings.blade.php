<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::tabs>
            <x-filament::tabs.item tag="a" :active="$this->tab === 'settings'" :href="\H2bit\S3Sync\Filament\Pages\Settings::getUrl()">
                Settings
            </x-filament::tabs.item>
            @if ($this->destinationConfigured)
                <x-filament::tabs.item tag="a" :active="$this->tab === 'sync'" :href="\H2bit\S3Sync\Filament\Pages\Settings::getUrl(['tab' => 'sync'])">
                    Manage sync
                </x-filament::tabs.item>
            @endif
            <x-filament::tabs.item tag="a" :active="$this->tab === 'info'" :href="\H2bit\S3Sync\Filament\Pages\Settings::getUrl(['tab' => 'info'])">
                Information
            </x-filament::tabs.item>
        </x-filament::tabs>

        @if ($this->tab === 'info')
            <x-filament::section>
                <x-slot name="heading">How S3 Sync works</x-slot>
                <p class="mb-4">Files continue to be served from local storage. The S3-compatible bucket is a backup copy; this package does not redirect reads or change local URLs.</p>
                <h3 class="font-semibold">Automatic mirroring</h3>
                <ol class="mb-4 list-inside list-decimal space-y-1">
                    <li>The package wraps <code>{{ $this->wrappedLocalDisk ?? 'the configured local disk' }}</code> in place under the same name <code>{{ $this->trackedDisk }}</code>.</li>
                    <li>Laravel plugins already using that disk need no disk-name change. There is no source-disk dropdown.</li>
                    <li>Successful writes, copies, and moves queue uploads or updates to the bucket.</li>
                    <li>Run a Laravel queue worker to process jobs and retry transient failures.</li>
                </ol>
                <p class="mb-4">Direct PHP, shell, or writes through the underlying untracked disk bypass interception; use analysis and explicit upload to reconcile them.</p>
                @unless ($this->trackedDiskReady)
                    <p class="text-sm text-danger-600">Wrapper not active. The tracked disk must have the same name as the configured local disk and use the local driver.</p>
                @endunless
                <h3 class="font-semibold">Deletion and recovery</h3>
                <ul class="list-inside list-disc space-y-1">
                    <li>Delete through the tracked disk only for intentional, authorized application deletions; these are mirrored to the bucket.</li>
                    <li>If a file disappears locally by another route, the bucket copy is kept. Inventory differences never cause remote deletion.</li>
                    <li>Bucket-only files can be restored. A different existing local file is not overwritten by default.</li>
                    <li>For files that existed before enabling the tracked disk, use Manage sync or <code>php artisan s3-sync:upload --all</code>.</li>
                </ul>
            </x-filament::section>
        @elseif ($this->tab === 'sync' && $this->destinationConfigured)
            @if ($this->syncResult)
                <x-filament::section>
                    <p>Uploaded: {{ $this->syncResult['uploaded'] ?? $this->syncResult['restored'] ?? 0 }} · Unchanged: {{ $this->syncResult['unchanged'] ?? 0 }} · Skipped: {{ $this->syncResult['skipped'] ?? 0 }} · Failed: {{ $this->syncResult['failed'] ?? 0 }}</p>
                </x-filament::section>
            @endif

            <x-filament::section>
                <x-slot name="heading">Local and bucket files</x-slot>
                <p class="mb-4 text-sm text-gray-600 dark:text-gray-300">{{ $this->syncTotalFiles }} entries. Serving stays local. Status uses SHA-256. Restore skips different local files; the source is never removed. Inventory display is capped at {{ config('s3-sync.sync.max_listed_files', 5000) }} entries.</p>
                <div
                    class="mb-4 flex flex-wrap items-center gap-3"
                    x-data="{ filterRows() { const status = this.$refs.status.value; const search = this.$refs.search.value.toLowerCase(); document.querySelectorAll('[data-sync-row]').forEach(row => { row.hidden = (!!status && row.dataset.status !== status) || !row.dataset.search.includes(search) }) } }"
                >
                    <input type="search" x-ref="search" x-on:input="filterRows()" placeholder="Filter by path or status…" class="rounded-lg border-gray-300">
                    <select x-ref="status" x-on:change="filterRows()" class="rounded-lg border-gray-300" aria-label="Filter by status">
                        <option value="">All states</option>
                        <option value="synced">Synced</option>
                        <option value="local_only">Local only</option>
                        <option value="local_changed">Local changed</option>
                        <option value="remote_changed">Bucket changed</option>
                        <option value="different">Different</option>
                        <option value="remote_only">Bucket only</option>
                    </select>
                    <x-filament::button color="warning" type="button" wire:click="syncUnsynced" wire:confirm="Sync all local files that are not identical to the bucket? Different bucket copies will be updated from local.">Sync all unsynced local files</x-filament::button>
                </div>
                @if ($this->bulkOperationId)
                    <div wire:poll.1s>
                        @php($progress = \Illuminate\Support\Facades\Cache::get('s3-sync.bulk.' . $this->bulkOperationId, []))
                        <p class="mb-2">{{ $progress['status'] ?? 'queued' }}: {{ $progress['processed'] ?? 0 }}/{{ $progress['total'] ?? 0 }} · {{ $progress['uploaded'] ?? 0 }} uploaded · {{ $progress['failed'] ?? 0 }} failed</p>
                        <progress class="w-full" max="100" value="{{ !empty($progress['total']) ? round(($progress['processed'] / $progress['total']) * 100) : 0 }}"></progress>
                        @if (!empty($progress['errors']))
                            <div class="mt-3 rounded-lg border border-danger-300 p-3 text-sm text-danger-700 dark:text-danger-300">
                                <p class="mb-2 font-semibold">Dettaglio file non caricati</p>
                                <ul class="list-inside list-disc space-y-1">
                                    @foreach (array_slice($progress['errors'], 0, 50) as $error)
                                        <li><code>{{ $error['path'] }}</code>: {{ $error['message'] }}</li>
                                    @endforeach
                                </ul>
                                @if (count($progress['errors']) > 50)
                                    <p class="mt-2">Sono mostrati i primi 50 errori.</p>
                                @endif
                            </div>
                        @elseif (($progress['failed'] ?? 0) > 0)
                            <p class="mt-2 text-sm text-danger-600">Errori di sincronizzazione senza dettaglio per file; controlla log Laravel e failed jobs.</p>
                        @endif
                    </div>
                @endif
                <form wire:submit.prevent="uploadSelected" class="space-y-4">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead><tr><th class="p-2 text-left">Select</th><th class="p-2 text-left">Path</th><th class="p-2 text-left">Local</th><th class="p-2 text-left">Bucket</th><th class="p-2 text-left">State</th></tr></thead>
                            <tbody>
                            @foreach ($this->syncFiles as $file)
                                <tr class="border-t" data-sync-row data-status="{{ $file['status'] ?? 'unknown' }}" data-search="{{ strtolower($file['path'] . ' ' . ($file['status'] ?? 'unknown')) }}">
                                    <td class="p-2"><input type="checkbox" value="{{ $file['path'] }}" wire:model="selectedPaths"></td>
                                    <td class="p-2 break-all">{{ $file['path'] }}</td>
                                    <td class="p-2">{{ $file['size'] === null ? '—' : number_format($file['size']) . ' B' }}</td>
                                    <td class="p-2">{{ ($file['remote_size'] ?? null) === null ? '—' : number_format($file['remote_size']) . ' B' }}</td>
                                    <td class="p-2">{{ $file['status'] ?? 'unknown' }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <x-filament::button type="submit" wire:confirm="Upload selected local files to the bucket? Existing remote files may be overwritten.">Upload selected</x-filament::button>
                        <x-filament::button color="gray" type="button" wire:click="restoreSelected" wire:confirm="Restore selected files from the bucket? Different existing local files will be skipped.">Restore selected</x-filament::button>
                        <x-filament::button color="gray" type="button" wire:click="uploadAll" wire:confirm="Upload all local files in the displayed inventory? Different bucket copies may be replaced.">Upload all local files in displayed inventory</x-filament::button>
                    </div>
                </form>
            </x-filament::section>
        @else
        <x-filament::section>
            <p class="text-sm text-gray-600 dark:text-gray-300">
                Credentials are encrypted in the database and never displayed again. Local storage remains the serving source.
            </p>
            <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">Tracked disk: <strong>{{ $this->trackedDisk }}</strong> · Wrapped local disk: <strong>{{ $this->wrappedLocalDisk ?? 'not configured' }}</strong>.</p>
            @unless ($this->trackedDiskReady)
                <p class="mt-2 text-sm text-danger-600">Wrapper not active. The tracked disk must have the same name as the configured local disk and use the local driver.</p>
            @endunless
        </x-filament::section>

        <form wire:submit="save" autocomplete="off" class="space-y-6">
            {{ $this->form }}

            <x-filament::button type="submit">
                Save settings
            </x-filament::button>
        </form>
        @endif
    </div>
</x-filament-panels::page>
