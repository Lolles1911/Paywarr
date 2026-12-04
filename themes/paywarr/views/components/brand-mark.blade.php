{{-- The Paywarr mark: a play button on the accent gradient. Shown until a logo is uploaded under Settings. --}}
<svg viewBox="0 0 64 64" fill="none" role="img" aria-label="{{ config('app.name') }}" {{ $attributes }}>
    <defs>
        <linearGradient id="paywarr-mark" x1="6" y1="4" x2="58" y2="62" gradientUnits="userSpaceOnUse">
            <stop offset="0" stop-color="#A78BFA" />
            <stop offset="1" stop-color="#EC4899" />
        </linearGradient>
    </defs>
    <rect x="2" y="2" width="60" height="60" rx="16" fill="url(#paywarr-mark)" />
    <path d="M25 21.5v21c0 1.6 1.8 2.6 3.1 1.7l16.4-10.5c1.2-.8 1.2-2.6 0-3.4L28.1 19.8c-1.3-.9-3.1.1-3.1 1.7z" fill="#FFFFFF" />
</svg>
