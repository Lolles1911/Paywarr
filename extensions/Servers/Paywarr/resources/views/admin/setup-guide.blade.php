<ol class="list-decimal space-y-4 ps-5 text-sm">
    <li>
        <p><strong>Verify the server.</strong> Use <em>Test connection</em> to check the server response, API credentials and libraries.</p>
        <x-filament::link :href="$statusUrl">Open Connection status</x-filament::link>
    </li>
    @if ($productsUrl)
        <li>
            <p><strong>Check the product.</strong> Select the included servers and libraries. In the Requests section, use <em>Preview Requests</em> to check destinations and package limits.</p>
            <x-filament::link :href="$productsUrl">Open Products</x-filament::link>
        </li>
    @endif
    @if ($invitationsUrl)
        <li>
            <p><strong>Send a test invitation.</strong> Start an active test subscription with an email you control. In Invitations, choose <em>New invitation</em>, select that subscription and leave email delivery enabled. Open the link as the test customer. If Requests are included, send one test request.</p>
            <x-filament::link :href="$invitationsUrl">Open Invitations</x-filament::link>
        </li>
    @endif
</ol>
