@if ($paginator->hasPages())
    <nav class="flex items-center justify-between gap-2 text-sm mt-4" aria-label="Recent request pages">
        @if ($paginator->onFirstPage())
            <span class="px-3 py-1.5 text-gray-600">« Previous</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" class="px-3 py-1.5 text-gray-400 hover:text-white">« Previous</a>
        @endif
        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" class="px-3 py-1.5 text-gray-400 hover:text-white">Next »</a>
        @else
            <span class="px-3 py-1.5 text-gray-600">Next »</span>
        @endif
    </nav>
@endif
