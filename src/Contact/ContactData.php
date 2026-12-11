<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Contact;

class ContactData
{
    /** Display name as supplied by the contact. */
    public string $name = '';

    /** @var list<string> Known email addresses, primary address first. */
    public array $emailAddresses = [];

    /** @var list<string> Telephone numbers, including country code if known. */
    public array $phoneNumbers = [];

    /** Date of birth, ISO 8601 (YYYY-MM-DD), only when known. */
    public ?string $birthDate = null;

    public string $street = '';
    public string $postalCode = '';
    public string $city = '';
    public string $country = '';

    /** @var list<string> User-editable address book categories. */
    public array $categories = [];

    /** Only explicit opt-in permits automated contact actions. */
    public bool $automationEnabled = false;

    /** Application-specific status, editable in the address book. */
    public string $status = '';

    public string $assignedAgent = '';
    public string $instructions = '';

    /** Native vCard PHOTO as a data URI or external URI; never fetched automatically. */
    public ?string $photo = null;

    public function __construct(public readonly string $uid)
    {
        if (trim($uid) === '') {
            throw new \InvalidArgumentException('Contact UID must not be empty.');
        }
    }

    /**
     * Set a bounded JPEG contact photo from original image bytes.
     * Original documents belong in Contact::getStorage(), not in the vCard.
     *
     * @example $data->setPhoto(file_get_contents('portrait.jpg'));
     * @see \Lack\MailAutomation\Contact::getStorage()
     */
    public function setPhoto(string $bytes): void
    {
        if (strlen($bytes) > 10_000_000) {
            throw new \InvalidArgumentException('Contact photo exceeds 10 MB.');
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] * $info[1] > 25_000_000) {
            throw new \InvalidArgumentException('Invalid or oversized contact photo.');
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new \InvalidArgumentException('Unsupported contact photo format.');
        }
        $ratio = min(1, 512 / max($info[0], $info[1]));
        $scaled = imagescale($image, max(1, (int)($info[0] * $ratio)), max(1, (int)($info[1] * $ratio)));
        if ($scaled === false) {
            throw new \RuntimeException('Cannot resize contact photo.');
        }
        ob_start();
        try {
            if (!imagejpeg($scaled, null, 85)) {
                throw new \RuntimeException('Cannot encode contact photo.');
            }
            $jpeg = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $this->photo = 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }
}
