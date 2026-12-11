<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Migration;

use Closure;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Replaces stored empty trust paths that carry the library's original class
 * name, {"type":"Webauthn\\TrustPath\\EmptyTrustPath"}, with [].
 *
 * The bundled library reads an empty trust path only as [] or with its own,
 * prefixed class name. Certificate trust paths are read by their "x5c" key
 * and need no change.
 */
class Version020800Date20261211113000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $connection,
	) {
	}

	/**
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update('twofactor_webauthn_regs')
			->set('trust_path', $qb->createNamedParameter('[]'))
			->where($qb->expr()->eq(
				'trust_path',
				$qb->createNamedParameter(json_encode(['type' => 'Webauthn\TrustPath\EmptyTrustPath'])),
			))
			->executeStatement();
	}
}
