<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Service;

use Exception;
use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntity;
use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntityMapper;
use OCA\TwoFactorWebauthn\Event\StateChanged;
use OCA\TwoFactorWebauthn\Model\Device;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithm\Manager;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithm\Signature\ECDSA;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithm\Signature\EdDSA;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithm\Signature\RSA;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithms;
use OCA\TwoFactorWebauthn\Vendor\Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use OCA\TwoFactorWebauthn\Vendor\Symfony\Component\Serializer\SerializerInterface;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\AndroidKeyAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\AttestationStatementSupportManager;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\FidoU2FAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\TPMAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticationExtensions\AuthenticationExtension;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticationExtensions\AuthenticationExtensions;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorAssertionResponse;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorAssertionResponseValidator;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorAttestationResponse;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorAttestationResponseValidator;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorSelectionCriteria;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\Denormalizer\WebauthnSerializerFactory;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredential;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialCreationOptions;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialDescriptor;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialOptions;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialParameters;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialRequestOptions;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialRpEntity;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialUserEntity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;
use Throwable;

class WebAuthnManager {
	public const TWOFACTORAUTH_WEBAUTHN_REGISTRATION = 'twofactorauth_webauthn_regs';
	public const TWOFACTORAUTH_WEBAUTHN_REQUEST = 'twofactorauth_webauthn_request';
	/**
	 * @var ISession
	 */
	private $session;
	/**
	 * @var PublicKeyCredentialEntityMapper
	 */
	private $mapper;
	/**
	 * @var IEventDispatcher
	 */
	private $eventDispatcher;

	/** @var LoggerInterface */
	private $logger;

	public function __construct(
		ISession $session,
		PublicKeyCredentialEntityMapper $mapper,
		IEventDispatcher $eventDispatcher,
		LoggerInterface $logger,
		private readonly IRequest $request,
		private readonly ISecureRandom $random,
		private readonly ITimeFactory $time,
	) {
		$this->session = $session;
		$this->mapper = $mapper;
		$this->eventDispatcher = $eventDispatcher;
		$this->logger = $logger;
	}

	/**
	 * @return array<string, mixed> the options for navigator.credentials.create() in their JSON form
	 */
	public function startRegistration(IUser $user, string $serverHost): array {
		$rpEntity = PublicKeyCredentialRpEntity::create(
			'Nextcloud',
			$this->stripPort($serverHost),
		);

		$userEntity = PublicKeyCredentialUserEntity::create(
			$user->getUID(),
			$user->getUID(),
			$user->getDisplayName(),
		);

		$challenge = $this->random->generate(32);

		$publicKeyCredentialParametersList = [
			PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
			PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
		];

		$authenticatorSelectionCriteria = AuthenticatorSelectionCriteria::create(
			AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_NO_PREFERENCE,
			AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_DISCOURAGED,
			AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_NO_PREFERENCE,
		);

		$publicKeyCredentialCreationOptions = PublicKeyCredentialCreationOptions::create(
			$rpEntity,
			$userEntity,
			$challenge,
			$publicKeyCredentialParametersList,
			$authenticatorSelectionCriteria,
			PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
			timeout: 60000,
		);

		return $this->storeOptions(self::TWOFACTORAUTH_WEBAUTHN_REGISTRATION, $publicKeyCredentialCreationOptions);
	}

	private function buildPacketAttestationStatementSupport(): PackedAttestationStatementSupport {
		$coseAlgorithmManager = Manager::create()->add(
			ECDSA\ES256::create(),
			ECDSA\ES512::create(),
			// Older authenticators still sign their attestation with SHA-1
			RSA\RS1::create(acknowledgeInsecureAlgorithm: true),
			RSA\RS256::create(),
			RSA\RS512::create(),
		);
		// EdDSA needs the optional sodium extension
		if (EdDSA\EdDSA::isSupported()) {
			$coseAlgorithmManager->add(new EdDSA\EdDSA());
		}

		return PackedAttestationStatementSupport::create($coseAlgorithmManager);
	}

	private function buildAttestationStatementSupportManager(): AttestationStatementSupportManager {
		// The manager supports the "none" format by itself
		return AttestationStatementSupportManager::create([
			FidoU2FAttestationStatementSupport::create(),
			AndroidKeyAttestationStatementSupport::create(),
			// Some TPMs still sign their attestation with SHA-1
			TPMAttestationStatementSupport::create($this->time, acknowledgeInsecureAlgorithm: true),
			$this->buildPacketAttestationStatementSupport(),
		]);
	}

	/**
	 * @param AttestationStatementSupportManager $attestationStatementSupportManager the attestation formats to read, only needed for registration responses
	 */
	private function buildSerializer(AttestationStatementSupportManager $attestationStatementSupportManager): SerializerInterface {
		return (new WebauthnSerializerFactory($attestationStatementSupportManager))->create();
	}

	/**
	 * Keeps the options in the session for the second step of the ceremony
	 *
	 * @return array<string, mixed> the options as decoded JSON
	 */
	private function storeOptions(string $key, PublicKeyCredentialOptions $options): array {
		$json = $this->buildSerializer(AttestationStatementSupportManager::create())->serialize(
			$options,
			'json',
			[AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
		);
		/** @var array<string, mixed> $jsonOptions */
		$jsonOptions = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
		$this->session->set($key, $jsonOptions);

		return $jsonOptions;
	}

	/**
	 * @template T of PublicKeyCredentialOptions
	 * @param class-string<T> $class
	 * @return T
	 */
	private function loadOptions(SerializerInterface $serializer, string $key, string $class): PublicKeyCredentialOptions {
		return $serializer->deserialize(json_encode($this->session->get($key), JSON_THROW_ON_ERROR), $class, 'json');
	}

	public function finishRegister(IUser $user, string $name, string $data): Device {
		if (!$this->session->exists(self::TWOFACTORAUTH_WEBAUTHN_REGISTRATION)) {
			throw new Exception('Twofactor Webauthn registration process was not properly initialized');
		}

		$attestationStatementSupportManager = $this->buildAttestationStatementSupportManager();
		$serializer = $this->buildSerializer($attestationStatementSupportManager);
		$ceremonyStepManagerFactory = new CeremonyStepManagerFactory();
		$ceremonyStepManagerFactory->setAttestationStatementSupportManager($attestationStatementSupportManager);
		$authenticatorAttestationResponseValidator = AuthenticatorAttestationResponseValidator::create(
			$ceremonyStepManagerFactory->creationCeremony(),
		);

		// Retrieve the PublicKeyCredentialCreationOptions object created earlier
		$publicKeyCredentialCreationOptions = $this->loadOptions($serializer, self::TWOFACTORAUTH_WEBAUTHN_REGISTRATION, PublicKeyCredentialCreationOptions::class);

		// Load the data
		$publicKeyCredential = $serializer->deserialize($data, PublicKeyCredential::class, 'json');
		$response = $publicKeyCredential->response;

		// Check if the response is an Authenticator Attestation Response
		if (!$response instanceof AuthenticatorAttestationResponse) {
			throw new \RuntimeException('Not an authenticator attestation response');
		}

		// Check the response against the request
		$credentialRecord = $authenticatorAttestationResponseValidator->check(
			$response,
			$publicKeyCredentialCreationOptions,
			$this->stripPort($this->request->getServerHost()),
		);

		$entity = PublicKeyCredentialEntity::fromCredentialRecord(
			$name,
			$credentialRecord,
			$this->time->getTime(),
		);
		$entity = $this->mapper->insert($entity);
		$this->eventDispatcher->dispatch(StateChanged::class, new StateChanged($user, true));
		return Device::fromPublicKeyCredentialEntity($entity);
	}

	/**
	 * @param IUser $user
	 * @return Device[]
	 */
	public function getDevices(IUser $user): array {
		$credentials = $this->mapper->findPublicKeyCredentials($user->getUID());
		return array_map(Device::fromPublicKeyCredentialEntity(...), $credentials);
	}

	private function stripPort(string $serverHost): string {
		/** @var ?string $serverHostWithoutPort */
		$serverHostWithoutPort = preg_replace('/(:\d+$)/', '', $serverHost);
		if ($serverHostWithoutPort === null) {
			throw new \RuntimeException("Failed to strip port from server host: preg_replace returned null (serverHost=$serverHost)");
		}

		return $serverHostWithoutPort;
	}

	/**
	 * @return list<PublicKeyCredentialDescriptor>
	 */
	private function getAllowedCredentials(string $uid): array {
		$activeDevices = array_values(array_filter(
			$this->mapper->findPublicKeyCredentials($uid),
			function ($device) {
				return ($device->isActive() === true);
			}
		));

		// List of registered PublicKeyCredentialDescriptor classes associated to the user
		return array_map(
			fn (PublicKeyCredentialEntity $credential) => $credential->toCredentialRecord()->getPublicKeyCredentialDescriptor(),
			$activeDevices
		);
	}

	/**
	 * @return array<string, mixed> the options for navigator.credentials.get() in their JSON form
	 */
	public function startAuthenticate(IUser $user, string $serverHost): array {
		$extensions = AuthenticationExtensions::create([
			AuthenticationExtension::create('loc', true),
			AuthenticationExtension::create('appid', "https://$serverHost"),
		]);

		$publicKeyCredentialRequestOptions = PublicKeyCredentialRequestOptions::create(
			$this->random->generate(32),
			$this->stripPort($serverHost),
			$this->getAllowedCredentials($user->getUID()),
			PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_DISCOURAGED,
			60000,
			$extensions,
		);

		return $this->storeOptions(self::TWOFACTORAUTH_WEBAUTHN_REQUEST, $publicKeyCredentialRequestOptions);
	}

	public function finishAuthenticate(IUser $user, string $data): bool {
		if (!$this->session->exists(self::TWOFACTORAUTH_WEBAUTHN_REQUEST)) {
			throw new Exception('Twofactor Webauthn request process was not properly initialized');
		}

		$serializer = $this->buildSerializer(AttestationStatementSupportManager::create());

		// Retrieve the Options passed to the device
		$publicKeyCredentialRequestOptions = $this->loadOptions($serializer, self::TWOFACTORAUTH_WEBAUTHN_REQUEST, PublicKeyCredentialRequestOptions::class);
		// Update in case some devices where deactivated in-between
		$publicKeyCredentialRequestOptions->allowCredentials = $this->getAllowedCredentials($user->getUID());

		// The factory's default algorithms, ES256 and RS256, are the ones startRegistration() offers
		$authenticatorAssertionResponseValidator = AuthenticatorAssertionResponseValidator::create(
			(new CeremonyStepManagerFactory())->requestCeremony(),
		);

		try {
			// Load the data
			$publicKeyCredential = $serializer->deserialize($data, PublicKeyCredential::class, 'json');
			$response = $publicKeyCredential->response;

			// Check if the response is an Authenticator Assertion Response
			if (!$response instanceof AuthenticatorAssertionResponse) {
				throw new \RuntimeException('Not an authenticator assertion response');
			}

			$entity = $this->mapper->findPublicKeyCredential(base64_encode($publicKeyCredential->rawId), $user->getUID());
			if ($entity === null) {
				throw new \RuntimeException('Unknown credential');
			}

			// Check the response against the request
			$credentialRecord = $authenticatorAssertionResponseValidator->check(
				$entity->toCredentialRecord(),
				$response,
				$publicKeyCredentialRequestOptions,
				$this->stripPort($this->request->getServerHost()),
				$user->getUID() // User handle
			);

			$entity->setCounter($credentialRecord->counter);
			$this->mapper->update($entity);

			return true;
		} catch (Throwable $e) {
			$this->logger->error('Could not verify WebAuthn: ' . $e->getMessage(), [
				'exception' => $e,
			]);

			return false;
		}
	}

	public function removeDevice(IUser $user, int $id) {
		$credential = $this->mapper->findById($id, $user->getUID());

		$this->mapper->delete($credential);

		$this->eventDispatcher->dispatchTyped(new StateChanged($user, false));
	}

	public function deactivateAllDevices(IUser $user) {
		foreach ($this->mapper->findPublicKeyCredentials($user->getUID()) as $credential) {
			$credential->setActive(false);
			$this->mapper->update($credential);
		}

		$this->eventDispatcher->dispatchTyped(new StateChanged($user, false, true));
	}

	public function changeActivationState(IUser $user, int $id, bool $active) {
		$credential = $this->mapper->findById($id, $user->getUID());

		$credential->setActive($active);

		$this->mapper->update($credential);

		$this->eventDispatcher->dispatchTyped(new StateChanged($user, $active));
	}
}
