<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Tests\Integration\Migration;

use ChristophWurst\Nextcloud\Testing\DatabaseTransaction;
use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntity;
use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntityMapper;
use OCA\TwoFactorWebauthn\Migration\Version020800Date20261211113000;
use OCP\Migration\IOutput;
use OCP\Server;

class Version020800Date20261211113000Test extends TestCase {
	use DatabaseTransaction;

	private const USER = 'migration-test-user';

	private PublicKeyCredentialEntityMapper $mapper;
	private Version020800Date20261211113000 $migration;

	protected function setUp(): void {
		parent::setUp();

		$this->mapper = Server::get(PublicKeyCredentialEntityMapper::class);
		$this->migration = Server::get(Version020800Date20261211113000::class);
	}

	public function testReplacesEmptyTrustPathsWithClassName(): void {
		$this->insert('legacy empty', '{"type":"Webauthn\\\\TrustPath\\\\EmptyTrustPath"}');
		$this->insert('legacy certificates', '{"type":"Webauthn\\\\TrustPath\\\\CertificateTrustPath","x5c":["MIIB"]}');
		$this->insert('current', '[]');

		$this->migration->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);

		$trustPaths = [];
		foreach ($this->mapper->findPublicKeyCredentials(self::USER) as $entity) {
			$trustPaths[$entity->getName()] = $entity->getTrustPath();
		}
		ksort($trustPaths);
		self::assertSame([
			'current' => '[]',
			'legacy certificates' => '{"type":"Webauthn\\\\TrustPath\\\\CertificateTrustPath","x5c":["MIIB"]}',
			'legacy empty' => '[]',
		], $trustPaths);
	}

	private function insert(string $name, string $trustPath): void {
		$entity = new PublicKeyCredentialEntity();
		$entity->setName($name);
		$entity->setPublicKeyCredentialId(base64_encode($name));
		$entity->setType('public-key');
		$entity->setTransports('[]');
		$entity->setAttestationType('none');
		$entity->setTrustPath($trustPath);
		$entity->setAaguid('00000000-0000-0000-0000-000000000000');
		$entity->setCredentialPublicKey(base64_encode('public key'));
		$entity->setUserHandle(self::USER);
		$entity->setCounter(0);
		$entity->setActive(true);
		$entity->setCreatedAt(1700000000);
		$this->mapper->insert($entity);
	}
}
