<?php
// RFC 9457 problem+json errors shared by every ImmGen API.

declare(strict_types=1);

namespace ImmGen\Api;

final class Problem extends \Exception
{
    public const BASE = 'https://rstats.immgen.org/api/problems/';

    // Stable problem types. Clients branch on `type`, never on `detail`.
    public const TITLES = [
        'not-found' => 'Resource not found',
        'gene-not-found' => 'Gene not found',
        'dataset-not-found' => 'Dataset not found',
        'file-not-found' => 'File not found',
        'ambiguous-symbol' => 'Symbol is ambiguous',
        'below-threshold' => 'Gene below the expression threshold',
        'gene-not-in-dataset' => 'Gene not measured in this dataset',
        'invalid-population-set' => 'Unknown population set',
        'invalid-parameter' => 'Invalid parameter',
        'release-not-available' => 'Data release not available',
        'batch-too-large' => 'Batch exceeds the cap',
        'method-not-allowed' => 'Method not allowed',
        'format-unavailable' => 'Format not available on this server',
        'backend-unavailable' => 'Data backend unavailable',
        'internal-error' => 'Internal server error',
    ];

    public function __construct(
        public readonly int $status,
        public readonly string $type,
        public readonly string $detail,
        public readonly array $extra = [],
    ) {
        parent::__construct($detail);
    }

    public function body(?string $instance = null): array
    {
        $body = [
            'type' => self::BASE . $this->type,
            'title' => self::TITLES[$this->type] ?? $this->type,
            'status' => $this->status,
            'detail' => $this->detail,
        ];
        if ($instance !== null) {
            $body['instance'] = $instance;
        }
        return $body + $this->extra;
    }
}
