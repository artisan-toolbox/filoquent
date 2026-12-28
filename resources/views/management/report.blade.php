<section id="{{ $section }}" class="report" aria-labelledby="{{ $section }}-title">
    <header class="report-heading">
        <div>
            <h2 id="{{ $section }}-title">
                {{ $missing ? __('filoquent::management.missing_files') : __('filoquent::management.quarantine') }}
                <span class="total">{{ trans_choice('filoquent::management.findings_total', $total) }}</span>
            </h2>
            <p>{{ $missing ? __('filoquent::management.missing_files_description') : __('filoquent::management.quarantine_description') }}</p>
        </div>
        @if ($missing)
            <nav class="switch" aria-label="{{ __('filoquent::management.missing_file_status') }}">
                <a href="{{ route('filoquent.dashboard', array_diff_key($filters, ['reviewed' => true])) }}#missing-files" @if (! $reviewed) aria-current="page" @endif>{{ __('filoquent::management.open') }}</a>
                <a href="{{ route('filoquent.dashboard', ['reviewed' => '1'] + $filters) }}#missing-files" @if ($reviewed) aria-current="page" @endif>{{ __('filoquent::management.acknowledged') }}</a>
            </nav>
        @endif
    </header>

    @if ($rows->isEmpty())
        <div class="empty">
            @if (isset($filters['q']) || isset($filters['disk']))
                <strong>{{ __('filoquent::management.no_matching_files') }}</strong>
                <span>{{ __('filoquent::management.check_filename') }}</span>
            @elseif (! $missing)
                <strong>{{ __('filoquent::management.no_quarantined_files') }}</strong>
            @elseif ($reviewed)
                <strong>{{ __('filoquent::management.no_acknowledged_missing_files') }}</strong>
            @else
                <strong>{{ __('filoquent::management.no_open_missing_files') }}</strong>
            @endif
            @if ($rows->cursor())
                <a href="{{ route('filoquent.dashboard', $filters) }}#{{ $section }}">{{ __('filoquent::management.return_to_first_page') }}</a>
            @endif
        </div>
    @else
        <ul class="findings">
            @foreach ($rows as $row)
                <li class="finding">
                    <div class="file">
                        <details>
                            <summary title="{{ $row->path }}">
                                <span class="chevron" aria-hidden="true">›</span>
                                <span class="filename">{{ \Illuminate\Support\Str::afterLast($row->path, '/') }}</span>
                                <span class="sr-only">{{ __('filoquent::management.full_storage_path') }}</span>
                            </summary>
                            <code class="full-path">{{ $row->path }}</code>
                        </details>
                        <div class="badges">
                            <span class="badge disk"><span>{{ __('filoquent::management.disk') }}</span> {{ $row->disk }}</span>
                            @if ($missing)<span class="badge variant"><span>{{ __('filoquent::management.variant') }}</span> {{ $row->variant }}</span>@endif
                        </div>
                    </div>
                    <div class="detail">
                        <span class="label">{{ $missing ? __('filoquent::management.owner') : __('filoquent::management.model') }}</span>
                        <span>
                            {{ $owners[$row->route] ?? __('filoquent::management.unresolved_route') }}
                            @if ($missing)<code>#{{ $row->owner }}</code>@endif
                        </span>
                        @if (! $missing)
                            <span class="label">{{ __('filoquent::management.consecutive_checks') }}</span>
                            <span>{{ $row->checks }}</span>
                        @endif
                    </div>
                    <div class="detail time">
                        @if ($missing && $reviewed)
                            <span class="label">{{ __('filoquent::management.acknowledged_utc') }}</span><time>{{ $row->acknowledged_at }}</time>
                        @endif
                        @if ($missing)
                            <span class="label">{{ __('filoquent::management.last_seen_utc') }}</span><time>{{ $row->last_seen_at }}</time>
                        @else
                            <span class="label">{{ __('filoquent::management.last_absent_utc') }}</span><time>{{ $row->last_absent_on }}</time>
                        @endif
                    </div>
                    <div class="action">
                        <span class="status {{ $missing ? ($reviewed ? 'resolved' : 'open') : ($row->authorized ? 'open' : 'waiting') }}">
                            @if ($missing)
                                {{ $reviewed ? __('filoquent::management.acknowledged_status') : __('filoquent::management.open') }}
                            @else
                                {{ $row->authorized ? __('filoquent::management.removal_authorized') : __('filoquent::management.under_review') }}
                            @endif
                        </span>
                        @if (isset($owners[$row->route]))
                            <form method="post" target="_blank" rel="noopener noreferrer" action="{{ route('filoquent.temporary-url', ['report' => $missing ? 'assetless' : 'quarantine', 'id' => $row->id, 'connection' => $activeConnection]) }}">
                                @csrf
                                <button class="button" type="submit" aria-label="{{ __($missing ? 'filoquent::management.check_restored_file' : 'filoquent::management.open_temporary_url', ['path' => $row->path]) }}">
                                    {{ $missing ? __('filoquent::management.check_restored') : __('filoquent::management.temporary_url') }}
                                </button>
                            </form>
                        @endif
                        @if ($missing && ! $reviewed)
                            <form method="post" action="{{ route('filoquent.assetless.acknowledge', ['id' => $row->id] + $filters) }}">
                                @csrf
                                <button class="acknowledge" type="submit" aria-label="{{ __('filoquent::management.acknowledge_file', ['path' => $row->path, 'owner' => $row->owner, 'variant' => $row->variant]) }}">{{ __('filoquent::management.acknowledge') }}</button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        <footer class="report-footer">
            <span>{{ trans_choice('filoquent::management.findings_on_page', $rows->count()) }}</span>
            @if ($rows->previousPageUrl() || $rows->nextPageUrl())
                <nav aria-label="{{ $missing ? __('filoquent::management.missing_files_pages') : __('filoquent::management.quarantine_pages') }}">
                    @if ($rows->previousPageUrl()) <a class="button" rel="prev" href="{{ $rows->previousPageUrl() }}">{{ __('filoquent::management.previous_page') }}</a> @endif
                    @if ($rows->nextPageUrl()) <a class="button" rel="next" href="{{ $rows->nextPageUrl() }}">{{ __('filoquent::management.next_page') }}</a> @endif
                </nav>
            @endif
        </footer>
    @endif
</section>
