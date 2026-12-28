<!doctype html>
<html lang="{{ str_replace('_', '-', $language) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('filoquent::management.title') }}</title>
    @include('filoquent::management.styles')
</head>
<body>
<a class="skip" href="#main">{{ __('filoquent::management.skip_to_findings') }}</a>
<div class="brand-bar">
    <div class="shell brand-line">
        <span class="brand"><img src="{{ $brandIcon }}" width="29" height="29" alt="">Filoquent</span>
        <span class="workspace">{{ __('filoquent::management.maintenance') }}</span>
        <span class="connection"><span>{{ __('filoquent::management.connection') }}</span> <code>{{ $activeConnection }}</code></span>
    </div>
</div>
<main id="main" class="shell">
    <header class="intro">
        <h1>{{ __('filoquent::management.storage_maintenance') }}</h1>
        <p>{{ __('filoquent::management.introduction') }}</p>
    </header>

    @if (session('filoquent_status'))
        <p class="notice" role="status">{{ session('filoquent_status') }}</p>
    @endif

    <form class="filters" method="get" action="{{ route('filoquent.dashboard') }}" role="search" aria-label="{{ __('filoquent::management.search_findings') }}">
        @if ($reviewed)<input type="hidden" name="reviewed" value="1">@endif
        @if (count($connections) > 1)
            <label for="connection">{{ __('filoquent::management.connection') }}
                <select id="connection" name="connection">
                    @foreach ($connections as $connection)
                        <option value="{{ $connection }}" @selected($connection === $activeConnection)>{{ $connection }}</option>
                    @endforeach
                </select>
            </label>
        @else
            <input type="hidden" name="connection" value="{{ $activeConnection }}">
        @endif
        <label class="search-field" for="search">{{ __('filoquent::management.find_file') }}
            <input id="search" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('filoquent::management.filename_or_path') }}" maxlength="8192">
        </label>
        <label for="disk">{{ __('filoquent::management.storage_disk') }}
            <input id="disk" type="text" name="disk" value="{{ $filters['disk'] ?? '' }}" placeholder="{{ __('filoquent::management.all_disks') }}" list="configured-disks" maxlength="255">
            <datalist id="configured-disks">
                @foreach (array_keys(config('filesystems.disks', [])) as $disk)<option value="{{ $disk }}"></option>@endforeach
            </datalist>
        </label>
        <label for="per-page">{{ __('filoquent::management.per_page') }}
            <select id="per-page" name="per_page">
                @foreach ($pageSizes as $size)
                    <option value="{{ $size }}" @selected($size === $perPage)>{{ $size }}</option>
                @endforeach
            </select>
        </label>
        <button class="button primary" type="submit">{{ __('filoquent::management.search') }}</button>
        @if (isset($filters['q']) || isset($filters['disk']))
            <a class="clear" href="{{ route('filoquent.dashboard', array_diff_key($filters, ['q' => true, 'disk' => true])) }}">{{ __('filoquent::management.clear_filters') }}</a>
        @endif
    </form>

    <nav class="jump" aria-label="{{ __('filoquent::management.jump_to_report') }}">
        <a href="#quarantine">{{ __('filoquent::management.quarantine') }} <span aria-hidden="true">↓</span></a>
        <a href="#missing-files">{{ __('filoquent::management.missing_files') }} <span aria-hidden="true">↓</span></a>
    </nav>

    @include('filoquent::management.report', ['missing' => false, 'rows' => $quarantine, 'total' => $quarantineTotal, 'section' => 'quarantine'])
    @include('filoquent::management.report', ['missing' => true, 'rows' => $assetless, 'total' => $assetlessTotal, 'section' => 'missing-files'])
</main>
</body>
</html>
