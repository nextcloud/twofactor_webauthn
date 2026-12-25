<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Tests\Unit\Service;

use OCA\TwoFactorWebauthn\AuditLog\Operation;
use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntity;
use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntityMapper;
use OCA\TwoFactorWebauthn\Db\Registration;
use OCA\TwoFactorWebauthn\Event\StateChanged;
use OCA\TwoFactorWebauthn\Service\U2FMigrator;
use OCA\TwoFactorWebauthn\Service\WebAuthnManager;
use OCA\TwoFactorWebauthn\Vendor\CBOR\ByteStringObject;
use OCA\TwoFactorWebauthn\Vendor\CBOR\MapObject;
use OCA\TwoFactorWebauthn\Vendor\CBOR\NegativeIntegerObject;
use OCA\TwoFactorWebauthn\Vendor\CBOR\TextStringObject;
use OCA\TwoFactorWebauthn\Vendor\CBOR\UnsignedIntegerObject;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithms;
use OCA\TwoFactorWebauthn\Vendor\Cose\Key\Ec2Key;
use OCA\TwoFactorWebauthn\Vendor\Cose\Key\Key;
use OCA\TwoFactorWebauthn\Vendor\Cose\Key\OkpKey;
use OCA\TwoFactorWebauthn\Vendor\Cose\Key\RsaKey;
use OCA\TwoFactorWebauthn\Vendor\ParagonIE\ConstantTime\Base64UrlSafe;
use OCA\TwoFactorWebauthn\Vendor\Symfony\Component\Uid\NilUuid;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorData;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\CredentialRecord;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\Exception\AuthenticatorResponseVerificationException;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\TrustPath\EmptyTrustPath;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebAuthnManagerTest extends TestCase {
	private const RP_ID = 'my.next.cloud';
	private const CHALLENGE = 'challenge';
	private const U2F_PUBLIC_KEY = "\x04u2f public key";

	/** @var ISession|MockObject */
	private $session;

	/** @var PublicKeyCredentialEntityMapper|MockObject */
	private $mapper;

	/** @var IEventDispatcher|MockObject */
	private $eventDispatcher;

	/** @var WebAuthnManager */
	private $manager;

	/** @var MockObject|LoggerInterface */
	private $logger;

	private IRequest&MockObject $request;
	private ISecureRandom&MockObject $random;
	private ITimeFactory&MockObject $time;
	private array $sessionData = [];

	protected function setUp(): void {
		parent::setUp();

		$this->session = $this->createMock(ISession::class);
		$this->mapper = $this->createMock(PublicKeyCredentialEntityMapper::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->random = $this->createMock(ISecureRandom::class);
		$this->time = $this->createMock(ITimeFactory::class);

		$this->session->method('set')->willReturnCallback(function (string $key, mixed $value): void {
			$this->sessionData[$key] = $value;
		});
		$this->session->method('exists')->willReturnCallback(fn (string $key): bool => array_key_exists($key, $this->sessionData));
		$this->session->method('get')->willReturnCallback(fn (string $key): mixed => $this->sessionData[$key] ?? null);
		$this->request->method('getServerHost')->willReturn(self::RP_ID);
		$this->random->method('generate')->willReturn(self::CHALLENGE);

		$this->manager = new WebAuthnManager(
			$this->session,
			$this->mapper,
			$this->eventDispatcher,
			$this->logger,
			$this->request,
			$this->random,
			$this->time,
		);
	}

	/**
	 * Records every event dispatched through dispatchTyped.
	 *
	 * @return \ArrayObject<int, object>
	 */
	private function captureTypedEvents(): \ArrayObject {
		$events = new \ArrayObject();
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(static function (object $event) use ($events): void {
				$events[] = $event;
			});
		return $events;
	}

	private function assertAuditEvent(Operation $operation, string $message, array $parameters, object $event): void {
		self::assertInstanceOf(CriticalActionPerformedEvent::class, $event);
		self::assertSame($message, $event->getLogMessage());
		self::assertSame($parameters, $event->getParameters());
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation->value, $event->getOperation());
		}
	}

	private function mockRegistrations(IUser $user, int $nr): void {
		$regs = [];
		for ($i = 0; $i < $nr; $i++) {
			$reg = new PublicKeyCredentialEntity();
			$reg->setId($i);
			$reg->setPublicKeyCredentialId("credential-id-$i");
			$reg->setName("key-$i");
			$reg->setUserHandle($user->getUID());
			$reg->setActive(true);
			$reg->setCreatedAt(null);
			$regs[] = $reg;
		}
		$this->mapper->expects(self::once())
			->method('findPublicKeyCredentials')
			->with($user->getUID())
			->willReturn($regs);
	}

	public function testGetDevices(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$this->mockRegistrations($user, 2);

		self::assertCount(2, $this->manager->getDevices($user));
	}

	public function testGetNoDevices(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$this->mockRegistrations($user, 0);

		self::assertEmpty($this->manager->getDevices($user));
	}

	public function testDisableWebAuthn(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$reg = new PublicKeyCredentialEntity();
		$reg->setId(420);
		$this->mapper->expects(self::once())
			->method('findById')
			->with(420, 'user123')
			->willReturn($reg);
		$this->mapper->expects(self::once())
			->method('delete')
			->with($reg);
		$events = $this->captureTypedEvents();

		$this->manager->removeDevice($user, 420);

		self::assertCount(2, $events);
		self::assertEquals(new StateChanged($user, false), $events[0]);
		$this->assertAuditEvent(Operation::DeviceRemoved, 'Two-factor WebAuthn device %s was removed for user %s', ['deviceId' => 420, 'userId' => 'user123'], $events[1]);
	}

	public function testChangeActivationStateLogsAuditEvent(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$reg = new PublicKeyCredentialEntity();
		$reg->setId(420);
		$this->mapper->expects(self::once())
			->method('findById')
			->with(420, 'user123')
			->willReturn($reg);
		$this->mapper->expects(self::once())
			->method('update')
			->with($reg);
		$events = $this->captureTypedEvents();

		$this->manager->changeActivationState($user, 420, false);

		self::assertCount(2, $events);
		$this->assertAuditEvent(Operation::DeviceStateChanged, 'Two-factor WebAuthn device %s of user %s was set to active: %s', ['deviceId' => 420, 'userId' => 'user123', 'active' => 'no'], $events[1]);
	}

	public function testDeactivateAllDevicesLogsAuditEvent(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$this->mockRegistrations($user, 2);
		$events = $this->captureTypedEvents();

		$this->manager->deactivateAllDevices($user);

		self::assertCount(2, $events);
		$this->assertAuditEvent(Operation::ProviderDisabled, 'Two-factor WebAuthn was disabled by an admin for user %s', ['userId' => 'user123'], $events[1]);
	}

	public function testStartRegistration(): void {
		$user = $this->createUser();

		$options = $this->manager->startRegistration($user, self::RP_ID . ':8443');

		self::assertSame($options, $this->session->get(WebAuthnManager::TWOFACTORAUTH_WEBAUTHN_REGISTRATION));
		self::assertSame(Base64UrlSafe::encodeUnpadded(self::CHALLENGE), $options['challenge']);
		self::assertSame(['id' => self::RP_ID, 'name' => 'Nextcloud'], $options['rp']);
		self::assertSame(['id' => Base64UrlSafe::encodeUnpadded('user123'), 'name' => 'user123', 'displayName' => 'User 123'], $options['user']);
		self::assertSame([
			['type' => 'public-key', 'alg' => Algorithms::COSE_ALGORITHM_ES256],
			['type' => 'public-key', 'alg' => Algorithms::COSE_ALGORITHM_EDDSA],
			['type' => 'public-key', 'alg' => Algorithms::COSE_ALGORITHM_RS256],
		], $options['pubKeyCredParams']);
		self::assertSame(['userVerification' => 'discouraged'], $options['authenticatorSelection']);
	}

	public static function creationTimes(): array {
		return [
			'without creation time' => [null],
			'with creation time' => [1700000000],
		];
	}

	/**
	 * @dataProvider creationTimes
	 */
	public function testStartAuthenticate(?int $createdAt): void {
		$user = $this->createUser();
		$device = $this->createDevice('credential id', 'public key', true);
		$device->setCreatedAt($createdAt);
		$disabledDevice = $this->createDevice('disabled credential id', 'public key', false);
		$this->mapper->method('findPublicKeyCredentials')
			->with('user123')
			->willReturn([$device, $disabledDevice]);

		$options = $this->manager->startAuthenticate($user, self::RP_ID . ':8443');

		self::assertSame($options, $this->session->get(WebAuthnManager::TWOFACTORAUTH_WEBAUTHN_REQUEST));
		self::assertSame(Base64UrlSafe::encodeUnpadded(self::CHALLENGE), $options['challenge']);
		self::assertSame(self::RP_ID, $options['rpId']);
		self::assertSame('preferred', $options['userVerification']);
		self::assertSame([['type' => 'public-key', 'id' => Base64UrlSafe::encodeUnpadded('credential id')]], $options['allowCredentials']);
		self::assertArrayNotHasKey('extensions', $options);
	}

	/**
	 * @dataProvider creationTimes
	 */
	public function testStartAuthenticateAddsAppIdForMigratedU2FCredentials(?int $createdAt): void {
		$user = $this->createUser();
		$migratedDevice = $this->createMigratedU2fDevice(self::U2F_PUBLIC_KEY, true);
		$migratedDevice->setCreatedAt($createdAt);
		$this->mapper->method('findPublicKeyCredentials')
			->willReturn([
				$this->createDevice('credential id', 'public key', true),
				$migratedDevice,
			]);

		$options = $this->manager->startAuthenticate($user, self::RP_ID . ':8443');

		self::assertSame([
			['type' => 'public-key', 'id' => Base64UrlSafe::encodeUnpadded('credential id')],
			['type' => 'public-key', 'id' => Base64UrlSafe::encodeUnpadded('u2f key handle')],
		], $options['allowCredentials']);
		self::assertSame(['appid' => 'https://' . self::RP_ID . ':8443'], $options['extensions']);
	}

	public function testStartAuthenticateIgnoresInactiveMigratedU2FCredentials(): void {
		$user = $this->createUser();
		$this->mapper->method('findPublicKeyCredentials')
			->willReturn([
				$this->createDevice('credential id', 'public key', true),
				$this->createMigratedU2fDevice(self::U2F_PUBLIC_KEY, false),
			]);

		$options = $this->manager->startAuthenticate($user, self::RP_ID);

		self::assertArrayNotHasKey('extensions', $options);
	}

	public static function supportedKeys(): array {
		[$ecKey, $ecCoseKey] = self::createAuthenticatorKey();
		[$edKey, $edCoseKey] = self::createEd25519AuthenticatorKey();
		[$rsaKey, $rsaCoseKey] = self::createRsaAuthenticatorKey();
		return [
			'ES256' => [$ecCoseKey, $ecKey],
			'EdDSA' => [$edCoseKey, $edKey],
			'RS256' => [$rsaCoseKey, $rsaKey],
		];
	}

	/**
	 * @dataProvider supportedKeys
	 */
	public function testFinishRegisterStoresDevice(string $coseKey): void {
		$user = $this->createUser();
		$this->time->method('getTime')->willReturn(1700000000);
		$inserted = null;
		$this->mapper->expects(self::once())
			->method('insert')
			->willReturnCallback(function (PublicKeyCredentialEntity $entity) use (&$inserted): PublicKeyCredentialEntity {
				$entity->setId(42);
				return $inserted = $entity;
			});
		$this->eventDispatcher->expects(self::once())
			->method('dispatch')
			->with(StateChanged::class, self::equalTo(new StateChanged($user, true)));
		$this->manager->startRegistration($user, self::RP_ID);

		$device = $this->manager->finishRegister($user, 'my key', self::createRegistrationResponse(self::CHALLENGE, 'credential id', $coseKey));

		self::assertSame([
			'entityId' => 42,
			'id' => base64_encode('credential id'),
			'name' => 'my key',
			'createdAt' => 1700000000,
			'active' => true,
		], $device->jsonSerialize());
		self::assertSame('user123', $inserted->getUserHandle());
		self::assertSame(base64_encode($coseKey), $inserted->getCredentialPublicKey());
		self::assertSame(0, $inserted->getCounter());
	}

	public function testFinishRegisterAcceptsSelfAttestation(): void {
		$user = $this->createUser();
		[$key, $coseKey] = self::createAuthenticatorKey();
		$this->mapper->expects(self::once())
			->method('insert')
			->willReturnCallback(function (PublicKeyCredentialEntity $entity): PublicKeyCredentialEntity {
				$entity->setId(42);
				return $entity;
			});
		$this->manager->startRegistration($user, self::RP_ID);

		$device = $this->manager->finishRegister($user, 'my key', self::createRegistrationResponse(self::CHALLENGE, 'credential id', $coseKey, $key));

		self::assertSame(base64_encode('credential id'), $device->jsonSerialize()['id']);
	}

	public function testFinishRegisterRejectsOtherChallenge(): void {
		$user = $this->createUser();
		[, $coseKey] = self::createAuthenticatorKey();
		$this->mapper->expects(self::never())
			->method('insert');
		$this->manager->startRegistration($user, self::RP_ID);

		$this->expectException(AuthenticatorResponseVerificationException::class);
		$this->manager->finishRegister($user, 'my key', self::createRegistrationResponse('other challenge', 'credential id', $coseKey));
	}

	/**
	 * @dataProvider supportedKeys
	 */
	public function testFinishAuthenticateUpdatesCounterOnly(string $coseKey, OpenSSLAsymmetricKey|string $signingKey): void {
		$user = $this->createUser();
		$device = $this->createDevice('credential id', $coseKey, true);
		$this->mapper->method('findPublicKeyCredentials')->willReturn([$device]);
		$this->mapper->method('findPublicKeyCredential')
			->with(base64_encode('credential id'), 'user123')
			->willReturn($device);
		$this->mapper->expects(self::once())
			->method('update')
			->with(self::callback(fn (PublicKeyCredentialEntity $entity): bool => $entity === $device
				&& $entity->getCounter() === 10
				&& array_keys($entity->getUpdatedFields()) === ['counter']));
		$this->manager->startAuthenticate($user, self::RP_ID);

		$result = $this->manager->finishAuthenticate($user, self::createAuthenticationResponse($signingKey, self::CHALLENGE, 'credential id', 10));

		self::assertTrue($result);
	}

	public function testFinishAuthenticateAcceptsMigratedU2fDevice(): void {
		$user = $this->createUser();
		[$key, , $u2fKey] = self::createAuthenticatorKey();
		$device = $this->createMigratedU2fDevice($u2fKey, true);
		$this->mapper->method('findPublicKeyCredentials')->willReturn([$device]);
		$this->mapper->method('findPublicKeyCredential')
			->with(base64_encode('u2f key handle'), 'user123')
			->willReturn($device);
		$this->mapper->expects(self::once())
			->method('update')
			->with(self::callback(fn (PublicKeyCredentialEntity $entity): bool => $entity->getCounter() === 4));
		$this->manager->startAuthenticate($user, self::RP_ID);

		$result = $this->manager->finishAuthenticate($user, self::createAuthenticationResponse($key, self::CHALLENGE, 'u2f key handle', 4, 'https://' . self::RP_ID));

		self::assertTrue($result);
	}

	public function testFinishAuthenticateRejectsDeviceDisabledAfterStart(): void {
		$user = $this->createUser();
		[$key, $coseKey] = self::createAuthenticatorKey();
		// The library checks allowCredentials only when the list isn't empty
		$device = $this->createDevice('credential id', $coseKey, true);
		$secondDevice = $this->createDevice('second credential id', $coseKey, true);
		$this->mapper->method('findPublicKeyCredentials')->willReturn([$device, $secondDevice]);
		$this->mapper->method('findPublicKeyCredential')
			->willReturn($secondDevice);
		$this->mapper->expects(self::never())
			->method('update');
		$this->manager->startAuthenticate($user, self::RP_ID);
		$secondDevice->setActive(false);

		$result = $this->manager->finishAuthenticate($user, self::createAuthenticationResponse($key, self::CHALLENGE, 'second credential id', 1));

		self::assertFalse($result);
	}

	public static function invalidAssertions(): array {
		[$key, $coseKey] = self::createAuthenticatorKey();
		[$otherKey] = self::createAuthenticatorKey();
		return [
			'other challenge' => [$coseKey, $key, 'other challenge'],
			'signature of other key' => [$coseKey, $otherKey, self::CHALLENGE],
		];
	}

	/**
	 * @dataProvider invalidAssertions
	 */
	public function testFinishAuthenticateRejectsInvalidAssertion(string $coseKey, OpenSSLAsymmetricKey $signingKey, string $challenge): void {
		$user = $this->createUser();
		$device = $this->createDevice('credential id', $coseKey, true);
		$this->mapper->method('findPublicKeyCredentials')->willReturn([$device]);
		$this->mapper->method('findPublicKeyCredential')
			->willReturn($device);
		$this->mapper->expects(self::never())
			->method('update');
		$this->manager->startAuthenticate($user, self::RP_ID);

		$result = $this->manager->finishAuthenticate($user, self::createAuthenticationResponse($signingKey, $challenge, 'credential id', 1));

		self::assertFalse($result);
	}

	private function createUser(): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$user->method('getDisplayName')->willReturn('User 123');
		return $user;
	}

	private function createDevice(string $credentialId, string $coseKey, bool $active): PublicKeyCredentialEntity {
		$credentialRecord = CredentialRecord::create(
			$credentialId,
			'public-key',
			[],
			'none',
			EmptyTrustPath::create(),
			new NilUuid(),
			$coseKey,
			'user123',
			0,
		);
		$device = PublicKeyCredentialEntity::fromPublicKeyCrendentialSource('key', $credentialRecord, 1700000000);
		$device->setActive($active);
		$device->resetUpdatedFields();
		return $device;
	}

	/**
	 * Builds the device the way MigrateU2F stores a twofactor_u2f registration
	 */
	private function createMigratedU2fDevice(string $u2fKey, bool $active): PublicKeyCredentialEntity {
		$registration = new Registration();
		$registration->setUserId('user123');
		$registration->setKeyHandle(Base64UrlSafe::encodeUnpadded('u2f key handle'));
		$registration->setPublicKey(base64_encode($u2fKey));
		$registration->setCounter(3);
		$device = PublicKeyCredentialEntity::fromPublicKeyCrendentialSource('u2f key', (new U2FMigrator())->migrateU2FRegistration($registration), null);
		$device->setActive($active);
		$device->resetUpdatedFields();
		return $device;
	}

	/**
	 * @return array{OpenSSLAsymmetricKey, string, string} the private key of a P-256 key pair, and its public key COSE encoded and in the raw U2F format
	 */
	private static function createAuthenticatorKey(): array {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$ec = openssl_pkey_get_details($key)['ec'];
		$x = str_pad($ec['x'], 32, "\0", STR_PAD_LEFT);
		$y = str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
		$coseKey = MapObject::create()
			->add(UnsignedIntegerObject::create(Key::TYPE), UnsignedIntegerObject::create(Key::TYPE_EC2))
			->add(UnsignedIntegerObject::create(Key::ALG), NegativeIntegerObject::create(Algorithms::COSE_ALGORITHM_ES256))
			->add(NegativeIntegerObject::create(Ec2Key::DATA_CURVE), UnsignedIntegerObject::create(Ec2Key::CURVE_P256))
			->add(NegativeIntegerObject::create(Ec2Key::DATA_X), ByteStringObject::create($x))
			->add(NegativeIntegerObject::create(Ec2Key::DATA_Y), ByteStringObject::create($y));
		return [$key, (string)$coseKey, "\x04" . $x . $y];
	}

	/**
	 * @return array{string, string} the sodium secret key and its COSE encoded public key
	 */
	private static function createEd25519AuthenticatorKey(): array {
		$keyPair = sodium_crypto_sign_keypair();
		$coseKey = MapObject::create()
			->add(UnsignedIntegerObject::create(Key::TYPE), UnsignedIntegerObject::create(Key::TYPE_OKP))
			->add(UnsignedIntegerObject::create(Key::ALG), NegativeIntegerObject::create(Algorithms::COSE_ALGORITHM_EDDSA))
			->add(NegativeIntegerObject::create(OkpKey::DATA_CURVE), UnsignedIntegerObject::create(OkpKey::CURVE_ED25519))
			->add(NegativeIntegerObject::create(OkpKey::DATA_X), ByteStringObject::create(sodium_crypto_sign_publickey($keyPair)));
		return [sodium_crypto_sign_secretkey($keyPair), (string)$coseKey];
	}

	/**
	 * @return array{OpenSSLAsymmetricKey, string} the private key and its COSE encoded public key
	 */
	private static function createRsaAuthenticatorKey(): array {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		$rsa = openssl_pkey_get_details($key)['rsa'];
		$coseKey = MapObject::create()
			->add(UnsignedIntegerObject::create(Key::TYPE), UnsignedIntegerObject::create(Key::TYPE_RSA))
			->add(UnsignedIntegerObject::create(Key::ALG), NegativeIntegerObject::create(Algorithms::COSE_ALGORITHM_RS256))
			->add(NegativeIntegerObject::create(RsaKey::DATA_N), ByteStringObject::create($rsa['n']))
			->add(NegativeIntegerObject::create(RsaKey::DATA_E), ByteStringObject::create($rsa['e']));
		return [$key, (string)$coseKey];
	}

	/**
	 * @param ?OpenSSLAsymmetricKey $attestationKey the new device's own key, to sign the attestation with. Without it, the response has no attestation.
	 */
	private static function createRegistrationResponse(string $challenge, string $credentialId, string $coseKey, ?OpenSSLAsymmetricKey $attestationKey = null): string {
		$authenticatorData = hash('sha256', self::RP_ID, true)
			. chr(AuthenticatorData::FLAG_UP | AuthenticatorData::FLAG_AT)
			. pack('N', 0) // signature counter
			. (new NilUuid())->toBinary() // AAGUID
			. pack('n', strlen($credentialId)) . $credentialId
			. $coseKey;
		$clientData = json_encode(['type' => 'webauthn.create', 'challenge' => Base64UrlSafe::encodeUnpadded($challenge), 'origin' => 'https://' . self::RP_ID]);
		$attestationStatement = MapObject::create();
		if ($attestationKey !== null) {
			openssl_sign($authenticatorData . hash('sha256', $clientData, true), $signature, $attestationKey, OPENSSL_ALGO_SHA256);
			$attestationStatement
				->add(TextStringObject::create('alg'), NegativeIntegerObject::create(Algorithms::COSE_ALGORITHM_ES256))
				->add(TextStringObject::create('sig'), ByteStringObject::create($signature));
		}
		$attestationObject = MapObject::create()
			->add(TextStringObject::create('fmt'), TextStringObject::create($attestationKey === null ? 'none' : 'packed'))
			->add(TextStringObject::create('attStmt'), $attestationStatement)
			->add(TextStringObject::create('authData'), ByteStringObject::create($authenticatorData));

		return json_encode([
			'id' => Base64UrlSafe::encodeUnpadded($credentialId),
			'rawId' => Base64UrlSafe::encodeUnpadded($credentialId),
			'type' => 'public-key',
			'response' => [
				'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
				'attestationObject' => Base64UrlSafe::encodeUnpadded((string)$attestationObject),
				'transports' => [],
			],
			'clientExtensionResults' => new \stdClass(),
		]);
	}

	/**
	 * @param OpenSSLAsymmetricKey|string $key an OpenSSL private key, or a sodium secret key to sign with EdDSA
	 * @param ?string $appId the U2F AppID whose hash the authenticator sends instead of the relying party ID hash. For a U2F key
	 *                       the library compares that hash with the hash of the origin, so a migrated device's AppID has to be the origin.
	 */
	private static function createAuthenticationResponse(OpenSSLAsymmetricKey|string $key, string $challenge, string $credentialId, int $counter, ?string $appId = null): string {
		$authenticatorData = hash('sha256', $appId ?? self::RP_ID, true)
			. chr(AuthenticatorData::FLAG_UP)
			. pack('N', $counter); // signature counter
		$clientData = json_encode(['type' => 'webauthn.get', 'challenge' => Base64UrlSafe::encodeUnpadded($challenge), 'origin' => 'https://' . self::RP_ID]);
		$signedData = $authenticatorData . hash('sha256', $clientData, true);
		if ($key instanceof OpenSSLAsymmetricKey) {
			openssl_sign($signedData, $signature, $key, OPENSSL_ALGO_SHA256);
		} else {
			$signature = sodium_crypto_sign_detached($signedData, $key);
		}

		return json_encode([
			'id' => Base64UrlSafe::encodeUnpadded($credentialId),
			'rawId' => Base64UrlSafe::encodeUnpadded($credentialId),
			'type' => 'public-key',
			'response' => [
				'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
				'authenticatorData' => Base64UrlSafe::encodeUnpadded($authenticatorData),
				'signature' => Base64UrlSafe::encodeUnpadded($signature),
				'userHandle' => Base64UrlSafe::encodeUnpadded('user123'),
			],
			'clientExtensionResults' => new \stdClass(),
		]);
	}
}
