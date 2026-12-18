<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\GenerateSecureToken;
use App\Actions\Snitch;
use App\DTOs\CreateSecretData;
use App\DTOs\CreateSecretResult;
use App\Enums\StatisticKey;
use App\Events\SecretBurned;
use App\Events\SecretRevealed;
use App\Models\Secret;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * This SecretService doesn't protect the president, but it does handle the business logic for secrets.
 */
final readonly class SecretService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        private StatisticService $statisticService,
        private Snitch $snitchAction,
        private GenerateSecureToken $generateSecureTokenAction,
    ) {
        //
    }

    /**
     * Create a new secret and return it along with its access token.
     */
    public function createSecret(CreateSecretData $data): CreateSecretResult
    {
        $result = DB::transaction(function () use ($data): CreateSecretResult {
            $accessToken = $this->generateSecureTokenAction->handle(length: Secret::TOKEN_LENGTH);

            $secret = Secret::create([
                'id' => $this->generateSecureTokenAction->handle(length: Secret::TOKEN_LENGTH),
                'access_token' => $accessToken,
                'content' => $data->content,
                'passphrase' => $data->passphrase,
                'expires_at' => now()->addSeconds($data->ttl),
            ]);

            $this->statisticService->incrementValue(
                StatisticKey::SecretsCreated,
            );

            return new CreateSecretResult($secret, $accessToken);
        });

        $this->snitchAction->handle($result->secret);

        return $result;
    }

    /**
     * Reveal a secret by returning its content and then permanently wipe its content from the database.
     *
     * The operation is performed atomically within a transaction, locking the row to prevent concurrent access.
     *
     * @throws ModelNotFoundException
     */
    public function revealSecret(Secret $secret): string
    {
        return DB::transaction(function () use ($secret) {
            $secret = Secret::query()
                ->whereKey($secret->getKey())
                ->available()
                ->lockForUpdate()
                ->firstOrFail();

            $content = $secret->content ?? '';

            $secret->update([
                'content' => null,
                'revealed_at' => now(),
            ]);

            $this->statisticService->incrementValue(StatisticKey::SecretsRevealed);

            event(new SecretRevealed($secret));

            return $content;
        });
    }

    /**
     * Verify if the provided access token matches the access token.
     */
    public function checkAccessToken(Secret $secret, #[SensitiveParameter] string $accessToken): bool
    {
        return Hash::check($accessToken, $secret->access_token);
    }

    /**
     * Verify if the provided passphrase matches the hashed passphrase.
     */
    public function checkPassphrase(Secret $secret, #[SensitiveParameter] ?string $passphrase = null): bool
    {
        // Return true if the secret doesn't require a passphrase
        if ($secret->passphrase === null) {
            return true;
        }

        // Return false if a passphrase is not provided when the secret requires one
        if ($passphrase === null || $passphrase === '') {
            return false;
        }

        return Hash::check($passphrase, $secret->passphrase);
    }

    /**
     * Validate the secret is available, the access token is correct, and, if required, validate the secret's passphrase.
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function validateAccessToAvailableSecret(
        Secret $secret,
        #[SensitiveParameter] string $accessToken,
        #[SensitiveParameter] ?string $passphrase = null,
    ): void {
        $this->validateAvailability(secret: $secret);
        $this->validateAccessToken(secret: $secret, accessToken: $accessToken);
        $this->validatePassphrase(secret: $secret, passphrase: $passphrase);
    }

    /**
     * Validate the secret is available.
     *
     * @throws ModelNotFoundException
     */
    public function validateAvailability(Secret $secret): void
    {
        throw_unless(
            $secret->is_available,
            ModelNotFoundException::class
        );
    }

    /**
     * Validate the access token for a secret is correct.
     *
     * @throws ModelNotFoundException
     */
    public function validateAccessToken(Secret $secret, #[SensitiveParameter] string $accessToken): void
    {
        throw_unless(
            $this->checkAccessToken(
                secret: $secret,
                accessToken: $accessToken
            ),
            ModelNotFoundException::class
        );
    }

    /**
     * Validate the passphrase for a secret if secret is passphrase-protected.
     *
     * @throws ValidationException
     */
    public function validatePassphrase(Secret $secret, #[SensitiveParameter] ?string $passphrase = null): void
    {
        if (! $secret->is_passphrase_protected) {
            return;
        }

        if (! $this->checkPassphrase(secret: $secret, passphrase: $passphrase)) {
            throw ValidationException::withMessages([
                'passphrase' => ['The passphrase is incorrect.'],
            ]);
        }
    }

    /**
     * Wipe the content of expired secrets from the database permanently.
     *
     * The secret model is preserved so the creator can still view its status on the receipt page.
     */
    public function wipeExpiredSecrets(): void
    {
        DB::transaction(function () {
            $wipedCount = Secret::toBeWiped()->update(['content' => null]);

            $this->statisticService->incrementValue(StatisticKey::SecretsExpired, $wipedCount);
        });
    }

    /**
     * Delete the secret from the database permanently.
     */
    public function burnSecret(Secret $secret): void
    {
        DB::transaction(function () use ($secret) {
            $secret->delete();

            $this->statisticService->incrementValue(StatisticKey::SecretsBurned);

            event(new SecretBurned($secret->id));
        });
    }
}
