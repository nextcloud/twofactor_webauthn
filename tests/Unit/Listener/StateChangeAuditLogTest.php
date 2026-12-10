<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Tests\Unit\Listener;

use OCA\TwoFactorWebauthn\Event\DeviceAction;
use OCA\TwoFactorWebauthn\Event\StateChanged;
use OCA\TwoFactorWebauthn\Listener\StateChangeAuditLog;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class StateChangeAuditLogTest extends TestCase {
	private IEventDispatcher&MockObject $eventDispatcher;
	private StateChangeAuditLog $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->listener = new StateChangeAuditLog($this->eventDispatcher);
	}

	public static function deviceActions(): array {
		return [
			'added' => [DeviceAction::Added, true, 'twofactor_webauthn.device.added', 'Two-factor WebAuthn device %s was added for user %s'],
			'removed' => [DeviceAction::Removed, false, 'twofactor_webauthn.device.removed', 'Two-factor WebAuthn device %s was removed for user %s'],
			'enabled' => [DeviceAction::Enabled, true, 'twofactor_webauthn.device.enabled', 'Two-factor WebAuthn device %s was enabled for user %s'],
			'disabled' => [DeviceAction::Disabled, false, 'twofactor_webauthn.device.disabled', 'Two-factor WebAuthn device %s was disabled for user %s'],
		];
	}

	/**
	 * @dataProvider deviceActions
	 */
	public function testLogsDeviceAction(DeviceAction $action, bool $enabled, string $operation, string $message): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(static function (CriticalActionPerformedEvent $event) use ($operation, $message): bool {
				self::assertSame($message, $event->getLogMessage());
				self::assertSame(['deviceId' => 42, 'userId' => 'alice'], $event->getParameters());
				self::assertFalse($event->getObfuscateParameters());
				if (method_exists($event, 'getOperation')) {
					self::assertSame($operation, $event->getOperation());
				}
				return true;
			}));

		$this->listener->handle(new StateChanged($user, $enabled, deviceAction: $action, deviceId: 42));
	}

	public function testIgnoresOtherEvents(): void {
		$this->eventDispatcher->expects(self::never())
			->method('dispatchTyped');

		$this->listener->handle(new Event());
	}

	public function testIgnoresStateChangeWithoutDevice(): void {
		$this->eventDispatcher->expects(self::never())
			->method('dispatchTyped');

		$this->listener->handle(new StateChanged($this->createMock(IUser::class), false, true));
	}
}
