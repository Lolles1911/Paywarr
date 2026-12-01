@use('Paymenter\Extensions\Servers\Wizarr\Wizarr')
<section class="container mt-14 max-w-xl">
    <div class="rounded-xl border border-neutral bg-background-secondary p-6">
        <h1 class="text-2xl font-semibold">{{ Wizarr::t('Shared invitation') }}</h1>
        @if($error)
            <p class="mt-3" role="alert">{{ $error }}</p>
        @endif
        @if($available)
            <p class="mt-3 font-semibold">{{ $product }} · {{ $server }}</p>
            <p class="mt-2">{{ Wizarr::t('Claim access for the account you are signed in with.') }}</p>
            <form method="post" action="{{ route('extensions.wizarr.public-invite.submit', $code) }}" class="mt-4">
                @csrf
                <button class="rounded-lg bg-primary px-4 py-2 font-semibold text-background" type="submit">{{ Wizarr::t('Claim access') }}</button>
            </form>
        @else
            <p class="mt-3">{{ Wizarr::t('This invitation is no longer available.') }}</p>
        @endif
    </div>
</section>
