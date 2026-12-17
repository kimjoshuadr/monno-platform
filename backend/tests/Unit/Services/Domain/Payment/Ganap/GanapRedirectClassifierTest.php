<?php

namespace Tests\Unit\Services\Domain\Payment\Ganap;

use HiEvents\Services\Domain\Payment\Ganap\DTOs\GanapRedirectKind;
use HiEvents\Services\Domain\Payment\Ganap\GanapRedirectClassifier;
use Tests\TestCase;

class GanapRedirectClassifierTest extends TestCase
{
    private GanapRedirectClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classifier = new GanapRedirectClassifier;
    }

    public function test_a_hosted_page_is_a_url(): void
    {
        $redirect = $this->classifier->classify('https://ganap.net/pay/GANAP-REF-1');

        $this->assertSame(GanapRedirectKind::URL, $redirect->kind);
        $this->assertSame('https://ganap.net/pay/GANAP-REF-1', $redirect->value);
        $this->assertNull($redirect->payUrl);
    }

    public function test_a_raw_qr_ph_payload_is_a_payload(): void
    {
        $payload = '00020101021226680009ph.pesonet0112GANAP-REF-2';

        $redirect = $this->classifier->classify($payload);

        $this->assertSame(GanapRedirectKind::QR_PAYLOAD, $redirect->kind);
        $this->assertSame($payload, $redirect->value);
        $this->assertNull($redirect->payUrl);
    }

    public function test_a_base64_image_uri_is_an_image(): void
    {
        $dataUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==';

        $redirect = $this->classifier->classify($dataUri);

        $this->assertSame(GanapRedirectKind::QR_IMAGE, $redirect->kind);
        $this->assertSame($dataUri, $redirect->value);
        $this->assertNull($redirect->payUrl);
    }

    public function test_an_image_url_is_an_image(): void
    {
        $redirect = $this->classifier->classify('https://cdn.ganap.net/qr/GANAP-REF-3.png');

        $this->assertSame(GanapRedirectKind::QR_IMAGE, $redirect->kind);
        $this->assertSame('https://cdn.ganap.net/qr/GANAP-REF-3.png', $redirect->value);
    }

    public function test_the_test_placeholder_is_a_payload_with_a_pay_link(): void
    {
        $redirect = $this->classifier->classify('GANAP-TEST-DO-NOT-PAY:GANAP-REF-4');

        $this->assertSame(GanapRedirectKind::QR_PAYLOAD, $redirect->kind);
        $this->assertSame('GANAP-TEST-DO-NOT-PAY:GANAP-REF-4', $redirect->value);
        $this->assertSame('https://ganap.net/pay/GANAP-REF-4', $redirect->payUrl);
    }
}
