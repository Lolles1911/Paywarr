{{-- Paywarr: copy of the default theme's register page with an "auth.register" hook added. --}}
<form method="POST"
    class="hub-register flex flex-col gap-2"
    wire:submit.prevent="submit" id="register">
    <div class="hub-register-heading">
        <x-logo class="h-10" />
        <span class="hub-kicker">{{ config('app.name') }}</span>
        <h1 class="text-2xl text-center mt-6">{{ __('auth.sign_up_title') }} </h1>
    </div>
    <div class="flex flex-col md:grid md:grid-cols-2 gap-4">
        <x-form.input name="first_name" type="text" :label="__('general.input.first_name')"
            :placeholder="__('general.input.first_name_placeholder')" wire:model="first_name" required />
        <x-form.input name="last_name" type="text" :label="__('general.input.last_name')"
            :placeholder="__('general.input.last_name_placeholder')" wire:model="last_name" required />

        <x-form.input name="email" type="email" :label="__('general.input.email')"
            :placeholder="__('general.input.email_placeholder')" required wire:model="email" divClass="col-span-2" />

        <x-form.input name="password" type="password" :label="__('general.input.password')" :placeholder="__('general.input.password_placeholder')"
            wire:model="password" required />
        <x-form.input name="password_confirm" type="password" :label="__('general.input.password_confirmation')"
            :placeholder="__('general.input.password_confirmation_placeholder')" wire:model="password_confirmation" required />

        <x-form.properties :custom_properties="$custom_properties" :properties="$properties" />
    
        @if(config('settings.tos'))
            <x-form.checkbox wire:model="tos" name="tos" required>
                {{ __('product.tos') }}
                <a href="{{ config('settings.tos') }}" target="_blank" class="text-primary hover:text-primary/80">
                    {{ __('product.tos_link') }}
                </a>
            </x-form.checkbox>
        @endif    
    </div>

    <x-captcha :form="'register'" />

    <x-button.primary class="w-full mt-2">{{ __('auth.sign_up') }}</x-button.primary>

    {{-- Paywarr: lets extensions add sign-up options, as "auth.login" does on the login page. --}}
    {!! hook('auth.register') !!}

    <div class="text-base text-center rounded-md py-2 mt-6 text-sm">
        {{ __('auth.already_have_account') }}
        <a class="text-sm text-secondary-500 text-secondary hover:underline" href="{{ route('login') }}" wire:navigate>
            {{ __('auth.sign_in') }}
        </a>
    </div>
</form>
