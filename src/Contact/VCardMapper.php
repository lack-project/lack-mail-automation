<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Contact;

use Sabre\VObject\Component\VCard;
use Sabre\VObject\Property\Binary;

/** @internal Maps known DTO fields without replacing unrelated vCard properties. */
final class VCardMapper
{
    private const NATIVE = [
        'uid', 'name', 'emailAddresses', 'phoneNumbers', 'birthDate', 'street',
        'postalCode', 'city', 'country', 'categories', 'photo', 'automationEnabled',
        'status', 'assignedAgent',
    ];

    /** @param class-string<ContactData> $class */
    public function read(VCard $card, string $class): ContactData
    {
        $data = new $class((string)$card->UID);
        $data->name = (string)$card->FN;
        $emails = array_values($card->select('EMAIL'));
        usort($emails, static function ($a, $b): int {
            $pref = static fn ($property): int => isset($property['PREF'])
                ? (int)(string)$property['PREF']
                : (str_contains(strtoupper((string)$property['TYPE']), 'PREF') ? 1 : 100);
            return $pref($a) <=> $pref($b);
        });
        $data->emailAddresses = array_values(array_unique(array_map(
            static fn ($value): string => strtolower(trim((string)$value)),
            $emails,
        )));
        // FN is mandatory; a fallback email display name is not a known name.
        if (in_array(strtolower(trim($data->name)), $data->emailAddresses, true)) {
            $data->name = '';
        }
        $data->phoneNumbers = array_values(array_map('strval', $card->select('TEL')));
        $data->birthDate = isset($card->BDAY) ? (string)$card->BDAY : null;
        if (isset($card->ADR)) {
            $address = $card->ADR->getParts();
            $data->street = (string)($address[2] ?? '');
            $data->city = (string)($address[3] ?? '');
            $data->postalCode = (string)($address[5] ?? '');
            $data->country = (string)($address[6] ?? '');
        }
        foreach ($card->select('CATEGORIES') as $property) {
            foreach ($property->getParts() as $category) {
                if ($category === 'lack:automation') {
                    $data->automationEnabled = true;
                } elseif (str_starts_with($category, 'lack:status:')) {
                    $status = substr($category, strlen('lack:status:'));
                    if ($data->status !== '' && $data->status !== $status) {
                        throw new \UnexpectedValueException('Multiple LACK contact statuses.');
                    }
                    $data->status = $status;
                } elseif (str_starts_with($category, 'lack:agent:')) {
                    $agent = substr($category, strlen('lack:agent:'));
                    if ($data->assignedAgent !== '' && $data->assignedAgent !== $agent) {
                        throw new \UnexpectedValueException('Multiple LACK contact agents.');
                    }
                    $data->assignedAgent = $agent;
                } else {
                    $data->categories[] = $category;
                }
            }
        }
        if (isset($card->PHOTO)) {
            $photo = $card->PHOTO;
            $data->photo = $photo instanceof Binary
                ? 'data:image/' . (strtolower((string)$photo['TYPE']) ?: 'jpeg')
                    . ';base64,' . base64_encode((string)$photo->getValue())
                : (string)$photo;
        }
        foreach ($this->customProperties($data) as $name => $property) {
            $key = $this->key($name);
            if (isset($card->$key)) {
                $property->setValue($data, $this->decode($property, (string)$card->$key));
            }
        }
        return $data;
    }

    /** Write only changed fields. A null baseline creates a new contact. */
    public function write(VCard $card, ContactData $data, ?array $before): void
    {
        $this->validate($data);
        $changed = static fn (string $name): bool =>
            $before === null || $before[$name] !== $data->$name;

        if ($changed('name')) {
            $card->FN = $data->name !== '' ? $data->name : ($data->emailAddresses[0] ?? $data->uid);
        }
        foreach (['emailAddresses' => 'EMAIL', 'phoneNumbers' => 'TEL'] as $name => $key) {
            if ($changed($name)) {
                // Keep parameters on unchanged address/telephone entries.
                $remaining = $data->$name;
                foreach ($card->select($key) as $property) {
                    $value = (string)$property;
                    if ($key === 'EMAIL') {
                        $value = strtolower(trim($value));
                    }
                    $index = array_search($value, $remaining, true);
                    if ($index === false) {
                        $card->remove($property);
                    } else {
                        unset($remaining[$index]);
                    }
                }
                foreach ($remaining as $value) {
                    $card->add($key, $value);
                }
                if ($key === 'EMAIL') {
                    foreach ($card->select('EMAIL') as $property) {
                        $preferred = strtolower(trim((string)$property)) === ($data->emailAddresses[0] ?? null);
                        if ((string)$card->VERSION === '4.0') {
                            unset($property['PREF']);
                            if ($preferred) {
                                $property['PREF'] = '1';
                            }
                        } else {
                            $types = isset($property['TYPE']) ? $property['TYPE']->getParts() : [];
                            $types = array_values(array_filter($types, static fn ($type) => strtoupper($type) !== 'PREF'));
                            if ($preferred) {
                                $types[] = 'PREF';
                            }
                            unset($property['TYPE']);
                            if ($types !== []) {
                                $property['TYPE'] = $types;
                            }
                        }
                    }
                }
            }
        }
        if ($changed('birthDate')) {
            unset($card->BDAY);
            if ($data->birthDate !== null) {
                $card->BDAY = $data->birthDate;
            }
        }
        if ($changed('street') || $changed('city') || $changed('postalCode') || $changed('country')) {
            $parts = isset($card->ADR) ? $card->ADR->getParts() : array_fill(0, 7, '');
            $parts[2] = $data->street;
            $parts[3] = $data->city;
            $parts[5] = $data->postalCode;
            $parts[6] = $data->country;
            if (isset($card->ADR)) {
                $card->ADR->setParts($parts);
            } elseif (implode('', $parts) !== '') {
                $card->add('ADR', $parts);
            }
        }
        if ($changed('categories') || $changed('automationEnabled')
            || $changed('status') || $changed('assignedAgent')) {
            $categories = $data->categories;
            if ($data->automationEnabled) {
                $categories[] = 'lack:automation';
            }
            if ($data->status !== '') {
                $categories[] = 'lack:status:' . $data->status;
            }
            if ($data->assignedAgent !== '') {
                $categories[] = 'lack:agent:' . $data->assignedAgent;
            }
            unset($card->CATEGORIES);
            if ($categories !== []) {
                $card->add('CATEGORIES', $categories);
            }
        }
        if ($changed('photo')) {
            unset($card->PHOTO);
            if ($data->photo !== null) {
                if ((string)$card->VERSION === '3.0' && preg_match(
                    '~^data:image/(jpeg|png);base64,(.+)$~D', $data->photo, $match,
                )) {
                    $card->add('PHOTO', base64_decode($match[2], true), [
                        'ENCODING' => 'b', 'TYPE' => strtoupper($match[1]),
                    ]);
                } else {
                    $card->add('PHOTO', $data->photo, ['VALUE' => 'URI']);
                }
            }
        }
        foreach ($this->customProperties($data) as $name => $property) {
            if (!$changed($name)) {
                continue;
            }
            $key = $this->key($name);
            unset($card->$key);
            $value = $property->getValue($data);
            if ($value !== null) {
                $card->add($key, $this->encode($value));
            }
        }
    }

    public function validate(ContactData $data): void
    {
        foreach ($data->emailAddresses as $email) {
            if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || strtolower(trim($email)) !== $email) {
                throw new \InvalidArgumentException('Invalid or non-normalized contact email.');
            }
        }
        if (!array_is_list($data->emailAddresses)
            || count(array_unique($data->emailAddresses)) !== count($data->emailAddresses)) {
            throw new \InvalidArgumentException('Contact email addresses must be a unique list.');
        }
        foreach ([$data->categories, $data->phoneNumbers] as $list) {
            if (!array_is_list($list) || array_filter($list, 'is_string') !== $list) {
                throw new \InvalidArgumentException('Contact categories and phone numbers must be string lists.');
            }
        }
        foreach ($data->categories as $category) {
            if ($category === 'lack:automation' || str_starts_with($category, 'lack:status:')
                || str_starts_with($category, 'lack:agent:')) {
                throw new \InvalidArgumentException('Use typed contact status, agent and automation fields.');
            }
        }
        foreach ([$data->status, $data->assignedAgent] as $value) {
            if ($value !== '' && !preg_match('/^[a-zA-Z0-9._-]+$/D', $value)) {
                throw new \InvalidArgumentException('Contact status and assigned agent must be stable identifiers.');
            }
        }
        if ($data->photo !== null && strlen($data->photo) > 2_000_000) {
            throw new \InvalidArgumentException('Contact photo exceeds encoded size limit.');
        }
        foreach ($this->customProperties($data) as $property) {
            if (!$property->isInitialized($data)) {
                throw new \InvalidArgumentException('Missing contact DTO default: ' . $property->getName());
            }
            $this->encode($property->getValue($data));
        }
    }

    /** @return array<string,\ReflectionProperty> */
    private function customProperties(ContactData $data): array
    {
        $properties = [];
        foreach ((new \ReflectionObject($data))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            if (!$property->isStatic() && !in_array($name, self::NATIVE, true)) {
                $type = $property->getType();
                if ($property->isReadOnly() || !$type instanceof \ReflectionNamedType
                    || !in_array($type->getName(), ['string', 'bool', 'int', 'float', 'array'], true)
                        && !is_subclass_of($type->getName(), \BackedEnum::class)) {
                    throw new \InvalidArgumentException('Unsupported contact DTO property: ' . $name);
                }
                $properties[$name] = $property;
            }
        }
        return $properties;
    }

    private function key(string $name): string
    {
        return 'X-LACK-' . strtoupper(preg_replace('/(?<!^)[A-Z]/', '-$0', $name));
    }

    private function encode(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof \BackedEnum => (string)$value->value,
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            is_scalar($value) => (string)$value,
            default => throw new \InvalidArgumentException('Unsupported contact field value.'),
        };
    }

    private function decode(\ReflectionProperty $property, string $value): mixed
    {
        $type = $property->getType()->getName();
        if (is_subclass_of($type, \BackedEnum::class)) {
            $backing = (new \ReflectionEnum($type))->getBackingType()->getName();
            return $type::from($backing === 'int' ? (int)$value : $value);
        }
        return match ($type) {
            'string' => $value,
            'bool' => match ($value) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw new \UnexpectedValueException('Invalid boolean contact field: ' . $property->getName()),
            },
            'int' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
                ?? throw new \UnexpectedValueException('Invalid integer contact field: ' . $property->getName()),
            'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE)
                ?? throw new \UnexpectedValueException('Invalid numeric contact field: ' . $property->getName()),
            'array' => json_decode($value, true, flags: JSON_THROW_ON_ERROR),
            default => throw new \LogicException('Unsupported contact field type: ' . $type),
        };
    }
}
