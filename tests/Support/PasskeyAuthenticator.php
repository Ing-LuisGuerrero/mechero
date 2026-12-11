<?php

namespace Tests\Support;

use App\Models\User;
use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\UnsignedIntegerObject;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\TrustPath\EmptyTrustPath;

/** Software signer for backend verification tests, not a browser or hardware authenticator. */
class PasskeyAuthenticator
{
    public readonly Passkey $passkey;

    private OpenSSLAsymmetricKey $key;

    private string $credentialId;

    private string $handle;

    private int $counter = 0;

    public function __construct(User $user)
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = openssl_pkey_get_details($this->key)['ec'];
        // OpenSSL can omit leading zero bytes. COSE requires fixed-width P-256 coordinates.
        $cose = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($public['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($public['y'], 32, "\0", STR_PAD_LEFT)));
        $this->credentialId = random_bytes(32);
        $this->handle = $user->getPasskeyUserHandle();
        $record = CredentialRecord::create(
            $this->credentialId, 'public-key', ['internal'], 'none', EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'), (string) $cose, $this->handle, 0,
        );
        $this->passkey = $user->passkeys()->create([
            'name' => 'Software test authenticator',
            'credential_id' => Base64UrlSafe::encodeUnpadded($this->credentialId),
            'credential' => json_decode(WebAuthn::toJson($record), true, flags: JSON_THROW_ON_ERROR),
        ]);
    }

    /** Test-only export for Chromium's virtual authenticator, never a production credential. */
    public function virtualAuthenticatorCredential(string $rpId): array
    {
        openssl_pkey_export($this->key, $pem);

        return [
            'credentialId' => base64_encode($this->credentialId),
            'isResidentCredential' => true,
            'rpId' => $rpId,
            'privateKey' => preg_replace('/-----[^-]+-----|\s/', '', $pem),
            'userHandle' => base64_encode($this->handle),
            'signCount' => 0,
        ];
    }

    public function assertion(
        PublicKeyCredentialRequestOptions $options,
        ?string $challenge = null,
        string $origin = 'https://mechero.test',
        string $rpId = 'mechero.test',
        bool $userVerified = true,
        bool $corruptSignature = false,
    ): PublicKeyCredential {
        $data = ['type' => 'webauthn.get', 'challenge' => Base64UrlSafe::encodeUnpadded($challenge ?? $options->challenge), 'origin' => $origin];
        $client = json_encode($data, JSON_THROW_ON_ERROR);
        $rpHash = hash('sha256', $rpId, true);
        $flags = chr($userVerified ? 5 : 1);
        $raw = $rpHash.$flags.pack('N', ++$this->counter);
        openssl_sign($raw.hash('sha256', $client, true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        if ($corruptSignature) {
            $signature = substr($signature, 0, -1).chr(ord(substr($signature, -1)) ^ 1);
        }

        return WebAuthn::fromJson(json_encode([
            'type' => 'public-key',
            'id' => Base64UrlSafe::encodeUnpadded($this->credentialId),
            'rawId' => Base64UrlSafe::encodeUnpadded($this->credentialId),
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($client),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($raw),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded($this->handle),
            ],
        ], JSON_THROW_ON_ERROR), PublicKeyCredential::class);
    }
}
