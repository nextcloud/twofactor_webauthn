<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Listener;

use OCA\TwoFactorWebauthn\Event\StateChanged;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\IEventListener;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * @template-implements IEventListener<StateChanged>
 */
class StateChangeAuditLog implements IEventListener {
	public function __construct(
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof StateChanged)) {
			return;
		}

		$action = $event->getDeviceAction();
		$deviceId = $event->getDeviceId();
		if ($action === null || $deviceId === null) {
			return;
		}

		$arguments = [
			'Two-factor WebAuthn device %s was ' . $action->value . ' for user %s',
			['deviceId' => $deviceId, 'userId' => $event->getUser()->getUID()],
			false,
		];
		// The operation parameter exists since Nextcloud 36
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = 'twofactor_webauthn.device.' . $action->value;
		}
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(...$arguments));
	}
}
