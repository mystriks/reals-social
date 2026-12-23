<?php
declare(strict_types=1);

namespace Reals\Network;

/**
 * Výsledek publikování (nebo mezikrok vyžadující polling).
 */
final class PublishResult
{
    public const STATUS_PUBLISHED   = 'published';
    public const STATUS_PROCESSING  = 'processing';  // čeká na PollJob (IG container / TT publish_id)
    public const STATUS_FAILED      = 'failed';

    /**
     * @param array<string,mixed> $meta  volitelná data pro payload jobu (container_id, upload_url, …)
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $remoteId = null,
        public readonly ?string $publicUrl = null,
        public readonly ?string $containerId = null,
        public readonly array $meta = [],
        public readonly ?string $errorMessage = null,
    ) {}

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function needsPolling(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'status'       => $this->status,
            'remote_id'    => $this->remoteId,
            'public_url'   => $this->publicUrl,
            'container_id' => $this->containerId,
            'meta'         => $this->meta,
            'error'        => $this->errorMessage,
        ];
    }
}
