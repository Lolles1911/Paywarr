@use('Paymenter\Extensions\Servers\Wizarr\Wizarr')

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
