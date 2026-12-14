@if(session('success'))
    <div class="bg-green-100 text-green-800 p-4 rounded mb-6">{{ session('success') }}</div>
@endif
@if($errors->any())
    @php($missingCard = session('missing_rate_card'))
    <div class="bg-red-100 text-red-800 p-4 rounded mb-6">
        <ul class="list-disc list-inside text-sm">
            @foreach($errors->all() as $error)
                @if($missingCard && $error === $missingCard['message'])
                    <li>{{ Str::beforeLast($error, 'edit rate cards') }}<a href="{{ $missingCard['url'] }}" class="underline font-medium">edit rate cards</a></li>
                @else
                    <li>{{ $error }}</li>
                @endif
            @endforeach
        </ul>
    </div>
@endif
@if(session('warnings'))
    <div class="bg-amber-100 text-amber-900 p-4 rounded mb-6 text-sm">
        <p class="font-semibold">Saved. Please check:</p>
        <ul class="list-disc list-inside">
            @foreach(session('warnings') as $warning)<li>{{ $warning }}</li>@endforeach
        </ul>
    </div>
@endif
