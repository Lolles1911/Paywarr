@use('Paymenter\Extensions\Servers\Wizarr\Wizarr')

@isset($createProductUrl)
    <x-filament::section icon="ri-server-line" data-paywarr-setup-next>
        <x-slot name="heading">{{ Wizarr::t('Finish setting up Paywarr') }}</x-slot>
        <x-slot name="description">{{ Wizarr::t('Check that your connection works, then create a product with the media libraries and request access you want to offer.') }}</x-slot>
        <div class="flex flex-wrap gap-3">
            <x-filament::button tag="a" :href="$checksUrl" color="gray">{{ Wizarr::t('Open setup checks') }}</x-filament::button>
            <x-filament::button tag="a" :href="$createProductUrl">{{ Wizarr::t('Create a product') }}</x-filament::button>
        </div>
    </x-filament::section>
@else
<x-filament::section icon="ri-server-line" data-paywarr-dashboard-setup>
    <x-slot name="heading">
        {{ Wizarr::t('Connect your first media server') }}
    </x-slot>

    <x-slot name="description">
        {{ Wizarr::t('In Servers, choose Paywarr and connect Plex, Jellyfin, Emby or Silo to start sending invitations.') }}
    </x-slot>

    <x-filament::button tag="a" :href="$createUrl">
        {{ Wizarr::t('Add a media server') }}
    </x-filament::button>
</x-filament::section>
@endisset
