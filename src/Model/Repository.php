<?php

namespace Playbloom\Model;

use Symfony\Component\Serializer\Attribute\SerializedName;

class Repository implements RepositoryInterface
{
    /** @var string */
    private $type;

    /** @var string */
    private $url;

    /**
     * @var string
     */
    #[SerializedName('installation-source')]
    private $installationSource = 'dist';

    public function __construct(string $url = '', string $type = 'git')
    {
        $this->url = $url;
        $this->type = $type;
    }

    /**
     * Get the string representation
     *
     * @return string
     */
    public function __toString()
    {
        return $this->url;
    }

    /**
     * A repository URL's identity, "host/path" in lower case, without scheme,
     * credentials, port, .git or a trailing slash, so that the HTTPS and SSH
     * forms of one repository compare equal. Null for a URL of neither form,
     * such as a local path.
     */
    public static function urlKey(string $url): ?string
    {
        $url = trim($url);
        if (preg_match('#^(?:https?|ssh|git)://(?:[^@/]+@)?([^/:]+)(?::\d+)?/(.+)$#i', $url, $matches)
            || preg_match('#^[^@/:]+@([^:/]+):(.+)$#', $url, $matches)) {
            $path = trim((string) preg_replace('#(?:\.git)?/*$#i', '', $matches[2]), '/');

            return '' === $path ? null : strtolower($matches[1] . '/' . $path);
        }

        return null;
    }

    /**
     * Get identifier
     */
    public function getId(): string
    {
        return md5($this->getUrl());
    }

    /**
     * {@inheritdoc}
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * {@inheritdoc}
     */
    public function setType(string $type): RepositoryInterface
    {
        $this->type = $type;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getUrl(): string
    {
        return $this->url;
    }

    /**
     * {@inheritdoc}
     */
    public function setUrl(string $url): RepositoryInterface
    {
        $this->url = $url;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getInstallationSource(): string
    {
        return $this->installationSource;
    }

    /**
     * {@inheritdoc}
     */
    public function setInstallationSource(string $installationSource): RepositoryInterface
    {
        $this->installationSource = $installationSource;

        return $this;
    }
}
