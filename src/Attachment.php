<?php

namespace TsfCorp\Email;

use JsonSerializable;

class Attachment implements JsonSerializable
{
    private string $path;
    private ?string $name;
    private string $disk;
    private bool $inline;
    private ?string $contentType;

    /**
     * An inline attachment is shown in the body, where the html references it by its name:
     * <img src="cid:{name}">. Without a content type, a file on the local disk is typed by its
     * extension and a file on any other disk is sent as application/octet-stream.
     */
    public function __construct(string $path, ?string $name = null, ?string $disk = 'local', bool $inline = false, ?string $contentType = null)
    {
        $this->path = $path;
        $this->name = $name;
        $this->disk = $disk;
        $this->inline = $inline;
        $this->contentType = $contentType;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function setDisk(string $disk): static
    {
        $this->disk = $disk;

        return $this;
    }

    public function setInline(bool $inline = true): static
    {
        $this->inline = $inline;

        return $this;
    }

    public function setContentType(?string $contentType): static
    {
        $this->contentType = $contentType;

        return $this;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function getDisk(): string
    {
        return $this->disk ?? 'local';
    }

    public function getName(): string
    {
        return $this->name ?? basename($this->path);
    }

    public function isInline(): bool
    {
        return $this->inline;
    }

    public function getContentType(): ?string
    {
        return $this->contentType;
    }

    public function toArray(): array
    {
        return [
            'path' => $this->getPath(),
            'disk' => $this->getDisk(),
            'name' => $this->getName(),
            'inline' => $this->isInline(),
            'content_type' => $this->getContentType(),
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
