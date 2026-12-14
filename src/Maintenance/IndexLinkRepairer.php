<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use PDO;
use RichmondSunlight\VideoProcessor\Resolution\RawTextResolver;

/**
 * Unlinks the video_index rows LinkAudit finds impossible, and resolves them again with the
 * resolvers as they now are; and resolves rows that were never linked, such as every bill
 * shown at a reconvened session or interim meeting, whose date was in no session.
 *
 * RawTextResolver's own pass reaches old videos only now and then (its sampling), so the
 * videos to resolve are listed here instead.
 */
class IndexLinkRepairer
{
    public function __construct(
        private PDO $pdo,
        private LinkAudit $audit,
        private RawTextResolver $resolver
    ) {
    }

    /**
     * What repair() would unlink, without changing anything.
     *
     * @return list<array{id:int, file_id:int, check:string, type:string, raw_text:string, linked_id:int}>
     */
    public function inspect(int $fileId): array
    {
        return $this->audit->findings($fileId);
    }

    /**
     * Unlink a video's impossible links, then resolve its unlinked rows.
     *
     * @return array{findings: list<array{id:int, file_id:int, check:string, type:string, raw_text:string, linked_id:int}>, resolved: int}
     */
    public function repair(int $fileId): array
    {
        $findings = $this->audit->findings($fileId);
        if ($findings !== []) {
            $unlink = $this->pdo->prepare('UPDATE video_index SET linked_id = NULL WHERE id = :id');
            $this->pdo->beginTransaction();
            try {
                foreach ($findings as $finding) {
                    $unlink->execute([':id' => $finding['id']]);
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        }
        return ['findings' => $findings, 'resolved' => $this->resolve($fileId)];
    }

    /**
     * Resolve a video's unlinked rows.
     *
     * @return int the number of rows linked
     */
    public function resolve(int $fileId): int
    {
        return (int) $this->resolver->resolveFile($fileId)['resolved'];
    }

    /**
     * The next videos, by file ID, with rows not linked.
     *
     * @param string|null $since only videos recorded on or after this date
     * @return list<int>
     */
    public function unresolvedVideos(int $afterFileId, int $limit, ?string $since = null): array
    {
        $sql = 'SELECT DISTINCT vi.file_id
            FROM video_index vi
            INNER JOIN files f ON f.id = vi.file_id
            WHERE vi.file_id > :after AND vi.linked_id IS NULL AND vi.ignored != \'y\'
              AND vi.type IN (\'bill\', \'legislator\')';
        $params = [':after' => $afterFileId];
        if ($since !== null) {
            $sql .= ' AND f.date >= :since';
            $params[':since'] = $since;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY vi.file_id LIMIT ' . max(1, $limit));
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
