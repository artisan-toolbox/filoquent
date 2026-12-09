@php
    $labels = [
        'deleted' => 'Deleted files',
        'missing' => 'Open missing-file findings',
        'quarantined' => 'Quarantined files',
        'checked' => 'Checked files',
        'restored' => 'Restored or unlinked files',
        'acknowledged' => 'Acknowledged missing files',
        'errors' => 'Inconclusive checks',
    ];
@endphp
Filoquent maintenance summary

@foreach ($counts as $name => $count)
{{ $labels[$name] }}: {{ $count }}
@endforeach
