<?php

namespace Playbloom\Service;

use Composer\MetadataMinifier\MetadataMinifier;
use Playbloom\Model\Repository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the last build published, read from the output directory Satis wrote:
 * packages.json's list of packages, and each package's versions in p2/.
 */
final class Catalogue
{
    public function __construct(
        private readonly Manager $manager,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $file = $this->dir() . '/packages.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $names = is_array($data) && is_array($data['available-packages'] ?? null) ? $data['available-packages'] : [];
        $names = array_values(array_filter($names, 'is_string'));
        sort($names);

        return $names;
    }

    /**
     * Every version published of $name, stable then development, in the order
     * Satis wrote them.
     *
     * @return list<array<string, mixed>>
     */
    public function versions(string $name): array
    {
        if (1 !== preg_match('~^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$~', $name)) {
            return [];
        }
        $versions = [];
        foreach (['', '~dev'] as $suffix) {
            $file = sprintf('%s/p2/%s%s.json', $this->dir(), $name, $suffix);
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $list = is_array($data) ? ($data['packages'][$name] ?? []) : [];
            if (!is_array($list) || [] === $list) {
                continue;
            }
            if ('composer/2.0' === ($data['minified'] ?? null)) {
                $list = MetadataMinifier::expand($list);
            }
            array_push($versions, ...array_values($list));
        }

        return $versions;
    }

    /**
     * The packages whose versions were built from the repository at $url, in
     * any of its forms: Satis records the URL its driver read, which for
     * GitLab and GitHub is the SSH form even when satis.json gives HTTPS.
     *
     * @return list<string>
     */
    public function packagesFrom(string $url): array
    {
        $key = Repository::urlKey($url);
        $packages = [];
        foreach ($this->names() as $name) {
            foreach ($this->versions($name) as $version) {
                $source = $version['source']['url'] ?? null;
                if (is_string($source) && ($source === $url || (null !== $key && Repository::urlKey($source) === $key))) {
                    $packages[] = $name;
                    break;
                }
            }
        }

        return $packages;
    }

    /**
     * When the last build wrote packages.json, or null before the first build.
     */
    public function builtAt(): ?\DateTimeImmutable
    {
        $time = @filemtime($this->dir() . '/packages.json');

        return false === $time ? null : new \DateTimeImmutable('@' . $time);
    }

    private function dir(): string
    {
        $dir = (string) ($this->manager->getConfig()->getOutputDir() ?: 'public');

        return str_starts_with($dir, '/') ? $dir : $this->projectDir . '/' . $dir;
    }
}
