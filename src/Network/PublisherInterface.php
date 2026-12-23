<?php
declare(strict_types=1);

namespace Reals\Network;

/**
 * Jednotné rozhraní pro publikování na sociální sítě.
 *
 * $job očekávané klíče (minimálně):
 *   - id, post_id, format (video|carousel|article), caption, payload (JSON decoded array)
 *
 * $account: řádek z reals_accounts (včetně access_token_enc / meta).
 */
interface PublisherInterface
{
    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $account
     * @throws ApiException
     */
    public function publish(array $job, array $account): PublishResult;
}
