<?php
declare(strict_types=1);

namespace Archetype\V1\User;

interface Repository
{

    /**
     * @param int $id
     * @return User
     */
    public function getById(int $id): User;

    /**
     * @param int $id
     * @return Profile
     */
    public function getProfileByUserId(int $id): Profile;

    /**
     * @param int $id
     * @return Email
     */
    public function getEmailByUserId(int $id): Email;

    /**
     * @param int $id
     * @return Dna
     */
    public function getDnaByUserId(int $id): Dna;

    /**
     * @param int $id
     * @return array
     */
    public function getProjectsByUserId(int $id): array;

}
