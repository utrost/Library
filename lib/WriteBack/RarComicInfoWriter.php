<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;

use Symfony\Component\Process\Process;

final class RarComicInfoWriter {
    public static function prepare(string $source, string $target, string $xmlFile, int $limit, array $values,
        bool $inspect, ?array $baseline, ?array $roles): array {
        self::run('inspect', $source, $xmlFile, $target, $limit);
        [$review, $xml] = ComicInfoWriter::prepareXml(file_get_contents($xmlFile), $values, $inspect, $baseline, $roles);
        if (!$inspect) {
            if ($xml === null) {
                if (!copy($source, $target)) throw new \RuntimeException('staging_failed');
            } else {
                if (file_put_contents($xmlFile, $xml) !== strlen($xml)) throw new \RuntimeException('staging_failed');
                self::run('write', $source, $xmlFile, $target, $limit);
                self::run('inspect', $target, $xmlFile, $target, $limit);
                [$verified] = ComicInfoWriter::prepareXml(file_get_contents($xmlFile), $values, true, $baseline, $roles);
                if ($verified['before'] !== $review['after']) throw new \DomainException('rar_verification_failed');
            }
        }
        return $review;
    }

    private static function run(string $action, string $source, string $xml, string $target, int $limit): void {
        $process = new Process(['python3', '-B', dirname(__DIR__).'/Metadata/reader/rar_comicinfo.py', $action, $source, $xml, $target, (string)$limit]);
        $process->setTimeout(130);
        $process->disableOutput();
        $result = $process->run();
        if (in_array($result, [3, 127], true)) throw new \DomainException('rar_writer_unavailable');
        if ($result !== 0) throw new \DomainException($action === 'inspect' ? 'rar_variant_unsupported' : 'rar_verification_failed');
    }
}
