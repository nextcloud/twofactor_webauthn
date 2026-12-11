<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Tests\Unit\AuditLog;

use OCA\TwoFactorWebauthn\AuditLog\AuditLogger;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class AuditLoggerTest extends TestCase {

	public static function eventProvider(): array {
		return [
			'registered' => [
				static fn (AuditLogger $logger, IUser $user) => $logger->deviceRegistered($user, 42),
				'twofactor_webauthn.device.registered',
				'Two-factor WebAuthn device %s was registered for user %s',
				['deviceId' => 42, 'userId' => 'alice'],
			],
			'removed' => [
				static fn (AuditLogger $logger, IUser $user) => $logger->deviceRemoved($user, 42),
				'twofactor_webauthn.device.removed',
				'Two-factor WebAuthn device %s was removed for user %s',
				['deviceId' => 42, 'userId' => 'alice'],
			],
			'activated' => [
				static fn (AuditLogger $logger, IUser $user) => $logger->deviceStateChanged($user, 42, true),
				'twofactor_webauthn.device.state_changed',
				'Two-factor WebAuthn device %s of user %s was set to active: %s',
				['deviceId' => 42, 'userId' => 'alice', 'active' => 'yes'],
			],
			'deactivated' => [
				static fn (AuditLogger $logger, IUser $user) => $logger->deviceStateChanged($user, 42, false),
				'twofactor_webauthn.device.state_changed',
				'Two-factor WebAuthn device %s of user %s was set to active: %s',
				['deviceId' => 42, 'userId' => 'alice', 'active' => 'no'],
			],
			'provider disabled' => [
				static fn (AuditLogger $logger, IUser $user) => $logger->providerDisabled($user),
				'twofactor_webauthn.provider.disabled',
				'Two-factor WebAuthn was disabled by an admin for user %s',
				['userId' => 'alice'],
			],
		];
	}

	/**
	 * @dataProvider eventProvider
	 */
	public function testDispatchesAuditEvent(callable $action, string $operation, string $message, array $parameters): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(static function (CriticalActionPerformedEvent $event) use ($operation, $message, $parameters): bool {
				self::assertSame($message, $event->getLogMessage());
				self::assertSame($parameters, $event->getParameters());
				self::assertFalse($event->getObfuscateParameters());
				if (method_exists($event, 'getOperation')) {
					self::assertSame($operation, $event->getOperation());
				}
				return true;
			}));

		$action(new AuditLogger($dispatcher), $user);
	}
}
