<?php
declare(strict_types=1);

namespace Archetype\V1\User;

use Archetype\Foundation\AbstractDataAccess;

class UserDataAccess extends AbstractDataAccess
{

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param int $id
     * @return array
     */
    public function getUser(int $id): array
    {
        /**
         */
        $default = $this->clientRegistry->get('default');
        $emails = $this->clientRegistry->get('emails');
        $user = $default->select(
            'select u.id, u.username, u.password_hash, u.uuid, p.name, p.age, p.id as profile_id, p.user_id
                   from public.users as u  
                   LEFT OUTER JOIN public.profiles as p ON p.user_id = u.id
                   where u.id =:id;',
            ['id' => $id]
        );
        $email = $emails->select(
            'select email, id
                   from `emails`
                   where `user_id` =:id;',
            ['id' => $id]
        );
        return [User::class => $user, Email::class => $email,];
    }

    /**
     * @param int $userId
     * @return array
     */
    public function getDna(int $userId): array
    {
        $emails = $this->clientRegistry->get('emails');
        $dna = $emails->select(
            'select *
                   from `dna`
                   where `user_id` = :id;',
            ['id' => $userId]
        );
        return [DnaLazy::class => $dna];
    }

    /**
     * @param int $userId
     * @return array
     */
    public function getProjects(int $userId): array
    {
        $default = $this->clientRegistry->get('default');
        $projects = $default->select(
            'SELECT p.id, p.name, p.description 
                    FROM public.project_assignments as pa 
                    LEFT JOIN public.projects as p ON p.id = pa.project_id
                    WHERE pa.user_id = :id;',
            ['id' => $userId]
        );
        return [ProjectsLazy::class => $projects];
    }

    /**
     * @param array $entityData
     * @return int
     */
    public function insertUsersTable(array $entityData): int
    {

    }

    /**
     * @param array $entityData
     * @param int $userId
     * @return int
     */
    public function insertProfilesTable(array $entityData, int $userId): int
    {

    }

    /**
     * @param array $entityData
     * @param int $userId
     * @return int
     */
    public function insertDnaTable(array $entityData, int $userId): int
    {

    }

    /**
     * @param array $entityData
     * @param int $userId
     * @return int
     */
    public function insertEmailsTable(array $entityData, int $userId): int
    {

    }

    /**
     * @param array $entityData
     * @return int
     */
    public function insertProjectsTable(array $entityData): int
    {

    }

    /**
     * @param iterable $projectsIds
     * @return void
     */
    public function insertCollectionProjectAssignmentsTable(iterable $projectsIds, int $userId): void
    {

    }

}
