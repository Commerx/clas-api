<?php

namespace App\Services\Payments;

/**
 * Everything the app needs to collect a card in Stripe's own sheet.
 *
 * The app used to collect the card itself and hand us a payment method id.
 * That works, but it cannot complete a 3-D Secure challenge: the charge comes
 * back needing one, and the app has nothing to present it with, so those
 * cards simply never pay. Stripe is also retiring the card widgets that flow
 * was built on.
 *
 * Handing the app a SetupIntent instead moves authentication to where it can
 * happen — inside Stripe's sheet, before any money is involved. The card is
 * attached to the customer on success, and the charge that follows uses a
 * card the issuer has already approved.
 *
 * `clientSecret` authorises exactly one SetupIntent and nothing else. It is
 * meant to reach the device, which is why there is no secret key here.
 */
class SetupSession
{
    public function __construct(
        public string $setupIntentId,
        public string $clientSecret,
        public string $customerId,
        public string $publishableKey,

        /**
         * Only present when the caller said which Stripe API version its SDK
         * speaks. The sheet needs this to list cards the customer already
         * has; without it the sheet still works, and simply starts empty.
         */
        public ?string $ephemeralKey = null,
    ) {}
}
