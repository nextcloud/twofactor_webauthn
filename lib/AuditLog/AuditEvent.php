<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\AuditLog;

use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;

final class AuditEvent {
	public static function deviceRegistered(IUser $user, int $deviceId): CriticalActionPerformedEvent {
		return self::create('twofactor_webauthn.device.registered', 'Two-factor WebAuthn device %s was registered for user %s', [
			'deviceId' => $deviceId,
			'userId' => $user->getUID(),
		]);
	}

	public static function deviceRemoved(IUser $user, int $deviceId): CriticalActionPerformedEvent {
		return self::create('twofactor_webauthn.device.removed', 'Two-factor WebAuthn device %s was removed for user %s', [
			'deviceId' => $deviceId,
			'userId' => $user->getUID(),
		]);
	}

	public static function deviceStateChanged(IUser $user, int $deviceId, bool $active): CriticalActionPerformedEvent {
		return self::create('twofactor_webauthn.device.state_changed', 'Two-factor WebAuthn device %s of user %s was set to active: %s', [
			'deviceId' => $deviceId,
			'userId' => $user->getUID(),
			'active' => $active ? 'yes' : 'no',
		]);
	}

	public static function providerDisabled(IUser $user): CriticalActionPerformedEvent {
		return self::create('twofactor_webauthn.provider.disabled', 'Two-factor WebAuthn was disabled by an admin for user %s', [
			'userId' => $user->getUID(),
		]);
	}

	/**
	 * The operation is attached on servers whose event supports it (Nextcloud 36+).
	 *
	 * @param array<string, string|int> $parameters
	 */
	private static function create(string $operation, string $message, array $parameters): CriticalActionPerformedEvent {
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $operation;
		}
		return new CriticalActionPerformedEvent(...$arguments);
	}
}
