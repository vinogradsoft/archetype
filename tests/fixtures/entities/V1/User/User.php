<?php
declare(strict_types=1);

namespace Archetype\V1\User;

use Archetype\Util\ArrayList;

class User
{

    private int $id;
    private string $username;
    private string $uuid;
    private Password $password;
    private Dna $dna;
    private Email $email;
    private ?Profile $profile;
    private ArrayList $projects;

    private object $helper;

    /**
     * @param Password $password
     * @param Email $email
     * @param string $username
     * @param string $uuid
     * @param Profile $profile
     * @param object $helper
     */
    public function __construct(
        Password $password,
        Email    $email,
        string   $username,
        string   $uuid,
        Profile  $profile,
        object   $helper
    )
    {
        $this->password = $password;
        $this->email = $email;
        $this->username = $username;
        $this->uuid = $uuid;
        $this->profile = $profile;
        $this->helper = $helper;
    }

    public function toVarDump()
    {
        return implode('<br>', [
            '<b>password</b>: ' . $this->password->getPassword(),
            $this->email->toVarDump(),
            '<b>username</b>: ' . $this->username,
            '<b>id</b>: ' . $this->id,
            '<b>uuid</b>: ' . $this->uuid,
            $this->profile->toVarDump(),
            $this->dna->toVarDump(),
        ]);
    }

    /**
     * @return object
     */
    public function getHelper(): object
    {
        return $this->helper;
    }

    /**
     * @param object $helper
     */
    public function setHelper(object $helper): void
    {
        $this->helper = $helper;
    }

    /**
     * @return Password
     */
    public function getPassword(): Password
    {
        return clone $this->password;
    }

    /**
     * @return Email
     */
    public function getEmail(): Email
    {
        return clone $this->email;
    }

    /**
     * @return string
     */
    public function getUsername(): string
    {
        return $this->username;
    }

    /**
     * @return string
     */
    public function getUuid(): string
    {
        return $this->uuid;
    }

    /**
     * @return Profile|null
     */
    public function getProfile(): ?Profile
    {
        if ($this->profile) {
            return clone $this->profile;
        }
        return null;
    }

    /**
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * @return Dna
     */
    public function getDna(): Dna
    {
        return $this->dna;
    }

    /**
     * @return ArrayList
     */
    public function getProjects(): ArrayList
    {
        return $this->projects;
    }

}