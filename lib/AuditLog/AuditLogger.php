<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\AuditLog;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;

class AuditLogger {
	public function __construct(
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	public function deviceRegistered(IUser $user, int $deviceId): void {
		$this->log('twofactor_webauthn.device.registered', 'Two-factor WebAuthn device %s was registered for user %s', [
			'deviceId' => $deviceId,
			'userId' => $user->getUID(),
		]);
	}

	public function deviceRemoved(IUser $user, int $deviceId): void {
		$this->log('twofactor_webauthn.device.removed', 'Two-factor WebAuthn device %s was removed for user %s', [
			'deviceId' => $deviceId,
			'userId' => $user->getUID(),
		]);
	}

	public function deviceStateChanged(IUser $user, int $deviceId, bool $active): void {
		$this->log('twofactor_webauthn.device.state_changed', 'Two-factor WebAuthn device %s of user %s was set to active: %s', [
			'deviceId' => $deviceId,
			'userId' => $user->getUID(),
			'active' => $active ? 'yes' : 'no',
		]);
	}

	public function providerDisabled(IUser $user): void {
		$this->log('twofactor_webauthn.provider.disabled', 'Two-factor WebAuthn was disabled by an admin for user %s', [
			'userId' => $user->getUID(),
		]);
	}

	/**
	 * The operation is attached on servers whose event supports it (Nextcloud 36+).
	 *
	 * @param array<string, string|int> $parameters
	 */
	private function log(string $operation, string $message, array $parameters): void {
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $operation;
		}
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(...$arguments));
	}
}
