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
use OCA\TwoFactorWebauthn\Event\StateChanged;
use OCA\TwoFactorWebauthn\Repository\WebauthnPublicKeyCredentialSourceRepository;
use OCA\TwoFactorWebauthn\Service\WebAuthnManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebAuthnManagerTest extends TestCase {

	/** @var ISession|MockObject */
	private $session;

	/** @var WebauthnPublicKeyCredentialSourceRepository|MockObject */
	private $repository;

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

	protected function setUp(): void {
		parent::setUp();

		$this->session = $this->createMock(ISession::class);
		$this->repository = $this->createMock(WebauthnPublicKeyCredentialSourceRepository::class);
		$this->mapper = $this->createMock(PublicKeyCredentialEntityMapper::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->random = $this->createMock(ISecureRandom::class);
		$this->time = $this->createMock(ITimeFactory::class);

		$this->manager = new WebAuthnManager(
			$this->session,
			$this->repository,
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

	public function testStartRegistrationFirstDevice(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$user->method('getDisplayName')->willReturn('User 123');
		$this->session->expects(self::once())
			->method('set');

		$this->manager->startRegistration($user, 'my.next.cloud');
	}

	private function createCredential(int $id, ?int $createdAt, string $aaguid): PublicKeyCredentialEntity {
		$credential = new PublicKeyCredentialEntity();
		$credential->setId($id);
		$credential->setName("key-$id");
		$credential->setPublicKeyCredentialId(base64_encode("credential-id-$id"));
		$credential->setType('public-key');
		$credential->setTransports(json_encode(['usb', 'nfc']));
		$credential->setAttestationType('none');
		$credential->setTrustPath(json_encode(['type' => 'Webauthn\\TrustPath\\EmptyTrustPath']));
		$credential->setAaguid($aaguid);
		$credential->setCredentialPublicKey(base64_encode('public-key'));
		$credential->setUserHandle('user123');
		$credential->setCounter(0);
		$credential->setActive(true);
		$credential->setCreatedAt($createdAt);
		return $credential;
	}

	public function testStartAuthenticateOmitsAppIdForWebAuthnCredentials(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$this->mapper->method('findPublicKeyCredentials')
			->willReturn([$this->createCredential(1, 1700000000, 'ee882879-721c-4913-9775-3dfcce97072a')]);

		$options = $this->manager->startAuthenticate($user, 'my.next.cloud');

		self::assertSame('my.next.cloud', $options->rpId);
		self::assertSame('preferred', $options->userVerification);
		self::assertCount(1, $options->allowCredentials);
		self::assertFalse($options->extensions->has('appid'));
		self::assertFalse($options->extensions->has('loc'));
	}

	public function testStartAuthenticateAddsAppIdForMigratedU2FCredentials(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$this->mapper->method('findPublicKeyCredentials')
			->willReturn([
				$this->createCredential(1, 1700000000, 'ee882879-721c-4913-9775-3dfcce97072a'),
				$this->createCredential(2, null, '00000000-0000-0000-0000-000000000000'),
			]);

		$options = $this->manager->startAuthenticate($user, 'my.next.cloud:8443');

		self::assertSame('my.next.cloud', $options->rpId);
		self::assertCount(2, $options->allowCredentials);
		self::assertSame('https://my.next.cloud:8443', $options->extensions->get('appid')->value());
	}

	public function testStartAuthenticateIgnoresInactiveMigratedU2FCredentials(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user123');
		$migrated = $this->createCredential(2, null, '00000000-0000-0000-0000-000000000000');
		$migrated->setActive(false);
		$this->mapper->method('findPublicKeyCredentials')
			->willReturn([
				$this->createCredential(1, 1700000000, 'ee882879-721c-4913-9775-3dfcce97072a'),
				$migrated,
			]);

		$options = $this->manager->startAuthenticate($user, 'my.next.cloud');

		self::assertCount(1, $options->allowCredentials);
		self::assertFalse($options->extensions->has('appid'));
	}
}
