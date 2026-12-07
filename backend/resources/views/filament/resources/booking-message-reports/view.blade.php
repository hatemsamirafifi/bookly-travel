<x-filament-panels::page>
    {{ $this->infolist }}

    <div wire:ignore>
        @if ($message)
            <x-filament::section>
                <x-slot name="heading">Reported message</x-slot>

                <x-slot name="description">
                    {{ str($message->sender_type)->headline() }} ·
                    <time datetime="{{ $message->created_at->toIso8601String() }}">
                        {{ $message->created_at->format('M j, Y H:i \U\T\C') }}
                    </time>
                </x-slot>

                <p dir="auto" class="whitespace-pre-wrap break-words">{{ $message->body }}</p>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
