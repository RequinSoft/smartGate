@foreach($movement->snapshots as $snapshot)<a href="{{ route('snapshots.show', $snapshot) }}" target="_blank" rel="noopener" title="Ampliar fotografía de {{ $snapshot->camera_name }}"><img class="vehicle-photo" src="{{ route('snapshots.show', $snapshot) }}" alt="Fotografía de {{ $snapshot->camera_name }}" loading="lazy" decoding="async"></a> @endforeach
@if($movement->snapshots->isEmpty())—@endif
