<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Persistence\PayloadCipher;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

test('payload rotation retains the record key ID and authenticates the original AAD', function (): void {
    $cipher = app(PayloadCipher::class);
    $old = random_bytes(32);
    config()->set('app.key', 'base64:'.base64_encode($old));
    config()->set('vaulter-ai.encryption.key_id', 'old.id');
    $aad = ['ai_chat_messages', 'tenant', 'message'];
    $payload = ['body' => 'hello'];
    $record = $cipher->encrypt($payload, $aad);
    $read = fn () => $cipher->decrypt($record['key_id'], $record['ciphertext'], $aad);

    config()->set('app.key', random_bytes(32));
    config()->set('vaulter-ai.encryption.key_id', 'new');
    config()->set('app.previous_keys', []);
    expect($read)->toThrow(RuntimeException::class, 'Authenticated decryption failed');

    config()->set('app.previous_keys', [random_bytes(32), 'base64:'.base64_encode($old)]);
    expect($read())->toBe($payload);
    expect(fn () => $cipher->decrypt('old.id', $record['ciphertext'], ['ai_chat_messages', 'other', 'message']))
        ->toThrow(RuntimeException::class, 'Authenticated decryption failed');

    config()->set('app.previous_keys', []);
    config()->set('vaulter-ai.encryption.keys', ['old.id' => $old]);
    expect($read())->toBe($payload);
});

test('mapped writes use the active master and reads still try APP_KEY for the same ID', function (): void {
    $cipher = app(PayloadCipher::class);
    $legacy = $cipher->encrypt(['value' => 1], []);
    $master = random_bytes(32);
    config()->set('vaulter-ai.encryption.keys', [$cipher->keyId() => 'base64:'.base64_encode($master)]);
    $mapped = $cipher->encrypt(['value' => 2], []);
    expect($cipher->decrypt($legacy['key_id'], $legacy['ciphertext'], []))->toBe(['value' => 1]);

    config()->set('vaulter-ai.encryption.keys', []);
    config()->set('app.key', $master);
    expect($cipher->decrypt($mapped['key_id'], $mapped['ciphertext'], []))->toBe(['value' => 2]);
});

test('cursor verification accepts previous masters only while configured', function (): void {
    $cipher = app(PayloadCipher::class);
    $old = random_bytes(32);
    config()->set('app.key', $old);
    $mac = $cipher->signMac('cursor');
    config()->set('app.key', random_bytes(32));
    config()->set('app.previous_keys', ['base64:'.base64_encode($old)]);
    expect($cipher->signMac('cursor'))->not->toBe($mac)
        ->and($cipher->verifyMac('cursor', $mac))->toBeTrue()
        ->and($cipher->verifyMac('cursor', rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), base64Url: true))->toBeTrue()
        ->and($cipher->verifyMac('changed', $mac))->toBeFalse();

    config()->set('app.previous_keys', []);
    expect($cipher->verifyMac('cursor', $mac))->toBeFalse();
    config()->set('vaulter-ai.encryption.keys', [$cipher->keyId() => $old]);
    expect($cipher->signMac('cursor'))->toBe($mac)
        ->and($cipher->verifyMac('cursor', $mac))->toBeTrue();
});

test('cursor verification retains previous mapped masters and rejects whitespace-only keys', function (): void {
    $cipher = app(PayloadCipher::class);
    $first = random_bytes(32);
    $second = random_bytes(32);
    config()->set('vaulter-ai.encryption.key_id', 'k1');
    config()->set('vaulter-ai.encryption.keys', ['k1' => $first, 'k2' => $second]);
    $mac = $cipher->signMac('cursor');

    config()->set('vaulter-ai.encryption.key_id', 'k2');
    expect($cipher->verifyMac('cursor', $mac))->toBeTrue();

    config()->set('vaulter-ai.encryption.keys', ['k2' => '   ']);
    expect(fn () => $cipher->signMac('cursor'))->toThrow(RuntimeException::class);
    config()->set('vaulter-ai.encryption.keys', ['k2' => 'base64:'.base64_encode('   ')]);
    expect(fn () => $cipher->signMac('cursor'))->toThrow(RuntimeException::class);
});
