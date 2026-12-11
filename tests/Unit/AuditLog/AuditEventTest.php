<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Tests\Unit\AuditLog;

use OCA\TwoFactorWebauthn\AuditLog\AuditEvent;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class AuditEventTest extends TestCase {

	public static function eventProvider(): array {
		return [
			'registered' => [
				static fn (IUser $user) => AuditEvent::deviceRegistered($user, 42),
				'twofactor_webauthn.device.registered',
				'Two-factor WebAuthn device %s was registered for user %s',
				['deviceId' => 42, 'userId' => 'alice'],
			],
			'removed' => [
				static fn (IUser $user) => AuditEvent::deviceRemoved($user, 42),
				'twofactor_webauthn.device.removed',
				'Two-factor WebAuthn device %s was removed for user %s',
				['deviceId' => 42, 'userId' => 'alice'],
			],
			'activated' => [
				static fn (IUser $user) => AuditEvent::deviceStateChanged($user, 42, true),
				'twofactor_webauthn.device.state_changed',
				'Two-factor WebAuthn device %s of user %s was set to active: %s',
				['deviceId' => 42, 'userId' => 'alice', 'active' => 'yes'],
			],
			'deactivated' => [
				static fn (IUser $user) => AuditEvent::deviceStateChanged($user, 42, false),
				'twofactor_webauthn.device.state_changed',
				'Two-factor WebAuthn device %s of user %s was set to active: %s',
				['deviceId' => 42, 'userId' => 'alice', 'active' => 'no'],
			],
			'provider disabled' => [
				static fn (IUser $user) => AuditEvent::providerDisabled($user),
				'twofactor_webauthn.provider.disabled',
				'Two-factor WebAuthn was disabled by an admin for user %s',
				['userId' => 'alice'],
			],
		];
	}

	/**
	 * @dataProvider eventProvider
	 */
	public function testEvent(callable $factory, string $operation, string $message, array $parameters): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		/** @var CriticalActionPerformedEvent $event */
		$event = $factory($user);

		self::assertSame($message, $event->getLogMessage());
		self::assertSame($parameters, $event->getParameters());
		self::assertFalse($event->getObfuscateParameters());
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation, $event->getOperation());
		}
	}
}
