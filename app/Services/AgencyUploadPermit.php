<?php

namespace App\Services;

use App\Exceptions\UploadConstraintException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

final class AgencyUploadPermit
{
    private const ATTRIBUTE = self::class;

    /** @var list<string> */
    private array $locks = [];

    public function __construct(private readonly PDO $session, private readonly string $namespace) {}

    public static function onPrimary(): self
    {
        $database = DB::connection();
        $session = $database->getPdo();

        if (! in_array($database->getDriverName(), ['mysql', 'mariadb'], true) || $session->getAttribute(PDO::ATTR_PERSISTENT)) {
            throw self::unavailable();
        }

        return new self($session, $database->getDatabaseName().'|'.config('cache.prefix'));
    }

    public function acquireSlot(string $scope, int $capacity): bool
    {
        for ($slot = 0; $slot < min(64, max(1, $capacity)); $slot++) {
            $name = hash('sha256', $this->namespace.'|agency-upload|'.$scope.'|'.$slot);
            $result = $this->scalar('SELECT GET_LOCK(?, 0)', $name);

            if ($result === null || $result === false) {
                throw self::unavailable();
            }

            if ((int) $result === 1) {
                $this->locks[] = $name;

                return true;
            }
        }

        return false;
    }

    public function attach(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /** Fence writes from requests whose original MySQL session was lost. */
    public static function assertCurrent(Request $request): void
    {
        $permit = $request->attributes->get(self::ATTRIBUTE);
        if ($permit instanceof self) {
            try {
                if (count($permit->locks) !== 2 || DB::connection()->getPdo() !== $permit->session) {
                    throw self::unavailable();
                }

                foreach ($permit->locks as $name) {
                    if ((int) $permit->scalar('SELECT IS_USED_LOCK(?) = CONNECTION_ID()', $name) !== 1) {
                        throw self::unavailable();
                    }
                }
            } catch (Throwable) {
                Log::warning('Agency upload lost admission ownership.');

                throw self::unavailable();
            }
        }
    }

    public function release(): void
    {
        foreach (array_reverse($this->locks) as $name) {
            try {
                $this->scalar('SELECT RELEASE_LOCK(?)', $name);
            } catch (Throwable) {
                Log::warning('Agency upload admission session could not be reached during release.');
            }
        }

        $this->locks = [];
    }

    private function scalar(string $sql, string $name): mixed
    {
        // Use the pinned PDO directly. Laravel must never reconnect this lock operation.
        $query = $this->session->prepare($sql);
        $query->execute([$name]);

        return $query->fetchColumn();
    }

    private static function unavailable(): UploadConstraintException
    {
        return new UploadConstraintException('Upload capacity is temporarily unavailable. Please try again.', statusCode: 503);
    }
}
