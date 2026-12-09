<?php

namespace Modules\Support\Traits;

use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * @property string|null $profile_photo_url
 */
trait HasProfilePhoto
{
    /**
     * Get the URL to the user's profile photo.
     *
     * @return Attribute
     */
    public function profilePhotoUrl(): Attribute
    {
        return Attribute::make(get: fn() => $this->defaultProfilePhotoUrl(
            $this->defaultProfilePhotoColor(),
            $this->defaultProfilePhotoBackgroundColor()
        ));
    }

    /**
     * Get the default profile photo URL if no profile photo has been uploaded.
     *
     * @param string $color
     * @param string $background
     * @return string
     */
    public function defaultProfilePhotoUrl(string $color = "FFFFFF", string $background = "F57C00"): string
    {
        // Drawn here as an inline SVG: no outside avatar service is called, so
        // the user's name never leaves the platform and the initials always show.
        $words = preg_split('/\s+/u', trim((string) $this->profilePhotoName()), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = mb_strtoupper(implode('', array_map(fn (string $word) => mb_substr($word, 0, 1), array_slice($words, 0, 2))));
        $initials = htmlspecialchars($initials !== '' ? $initials : '?', ENT_QUOTES | ENT_XML1, 'UTF-8');
        $color = preg_match('/^[0-9A-Fa-f]{6}$/', $color) ? $color : 'FFFFFF';
        $background = preg_match('/^[0-9A-Fa-f]{6}$/', $background) ? $background : 'F57C00';

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
            . '<rect width="64" height="64" fill="#' . $background . '"/>'
            . '<text x="50%" y="50%" dy=".35em" text-anchor="middle" fill="#' . $color . '" '
            . 'font-family="Arial, Helvetica, sans-serif" font-size="26" font-weight="600">' . $initials . '</text></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Define the attribute the holds the model name
     *
     * @return string
     */
    public function profilePhotoName(): string
    {
        return $this->name;
    }

    /**
     * Default profile photo color
     *
     * @return string
     */
    public function defaultProfilePhotoColor(): string
    {
        return "FFFFFF";
    }

    /**
     * Default profile photo background color
     *
     * @return string
     */
    public function defaultProfilePhotoBackgroundColor(): string
    {
        return "F57C00";
    }
}
