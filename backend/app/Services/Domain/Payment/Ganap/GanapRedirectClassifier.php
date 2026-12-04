<?php

namespace HiEvents\Services\Domain\Payment\Ganap;

use HiEvents\Services\Domain\Payment\Ganap\DTOs\GanapRedirectDTO;
use HiEvents\Services\Domain\Payment\Ganap\DTOs\GanapRedirectKind;

/**
 * Ganap returns whatever the buyer should be handed in a single `redirectUrl`
 * field, and the shape of that string is the only thing that says how to use
 * it: a hosted page to visit, a raw QR Ph payload to render, or an image to
 * show. The test-mode placeholder is a payload that can only be completed at
 * ganap.net, so it carries a pay link as well.
 */
class GanapRedirectClassifier
{
    public const TEST_PLACEHOLDER_PREFIX = 'GANAP-TEST-DO-NOT-PAY:';

    private const PAY_URL_PREFIX = 'https://ganap.net/pay/';

    private const QR_PAYLOAD_PREFIX = '0002';

    private const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp'];

    public function classify(string $redirectUrl): GanapRedirectDTO
    {
        if (str_starts_with($redirectUrl, self::TEST_PLACEHOLDER_PREFIX)) {
            return new GanapRedirectDTO(
                kind: GanapRedirectKind::QR_PAYLOAD,
                value: $redirectUrl,
                payUrl: self::PAY_URL_PREFIX.substr($redirectUrl, strlen(self::TEST_PLACEHOLDER_PREFIX)),
            );
        }

        if (str_starts_with($redirectUrl, self::QR_PAYLOAD_PREFIX)) {
            return new GanapRedirectDTO(GanapRedirectKind::QR_PAYLOAD, $redirectUrl);
        }

        if (str_starts_with($redirectUrl, 'data:image')) {
            return new GanapRedirectDTO(GanapRedirectKind::QR_IMAGE, $redirectUrl);
        }

        if ($this->isAbsoluteUrl($redirectUrl)) {
            return new GanapRedirectDTO(
                kind: $this->isImageUrl($redirectUrl) ? GanapRedirectKind::QR_IMAGE : GanapRedirectKind::URL,
                value: $redirectUrl,
            );
        }

        return new GanapRedirectDTO(GanapRedirectKind::QR_PAYLOAD, $redirectUrl);
    }

    private function isAbsoluteUrl(string $value): bool
    {
        return str_starts_with($value, 'https://') || str_starts_with($value, 'http://');
    }

    private function isImageUrl(string $url): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array($extension, self::IMAGE_EXTENSIONS, true);
    }
}
