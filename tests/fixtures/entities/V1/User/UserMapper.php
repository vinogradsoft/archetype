<?php
declare(strict_types=1);

namespace Archetype\V1\User;

use Archetype\Foundation\AbstractMapper;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\OperationState;
use Closure;

/**
 */
class UserMapper extends AbstractMapper
{

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param Email $email
     * @param Closure|null $extractor
     * @return User
     */
    public function getUserByEmail(Email $email, ?Closure $extractor = null): User
    {
        if ($entity = $this->identityMap->get($this->entitySchema->pkFromArguments('getUserByEmail', $email))) {
            return $entity;
        }
        if ($extractor !== null) {
            $data = $extractor($email, $this->dataAccess);
        } else {
            $data = $this->dataAccess->getUserByEmail($email);
        }
        if ($entity = $this->identityMap->get($this->entitySchema->extractPkFromRow(User::class, $data))) {
            return $entity;
        }
        $entity = $this->objectConstructor->buildForUser($data, $this);
        $this->identityMap->add($this->entitySchema->pkFromEntity($entity), $entity);
        return $entity;
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param int $id
     * @param Closure|null $extractor
     * @return User
     */
    public function getUser(int $id, ?Closure $extractor = null): User
    {
        if ($entity = $this->identityMap->get($this->entitySchema->pkFromArguments('getUser', $id))) {
            return $entity;
        }
        if ($extractor !== null) {
            $data = $extractor($id, $this->dataAccess);
        } else {
            $data = $this->dataAccess->getUser($id);
        }

        $entity = $this->objectConstructor->buildForUser($data, $this);
        $this->identityMap->add($this->entitySchema->pkFromEntity($entity), $entity);
        return $entity;
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @throws \ReflectionException
     */
    public function loadDna(DnaLazy $dna, int|null $predicate): void
    {
        $data = $this->dataAccess->getDna($predicate);
        $this->objectConstructor->hydrateDna($dna, $data);
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @throws \ReflectionException
     */
    public function loadProjects(ProjectsLazy $projects, int|null $predicate)
    {
        $data = $this->dataAccess->getProjects($predicate);
        $this->objectConstructor->hydrateProjectsLazy($projects, $data, $this);
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @inheritDoc
     */
    public function insert(
        object         $entity,
        array          &$insert,
        array          &$update,
        array          &$delete,
        MapperRegistry $mapperRegistry,
        OperationState $operationState
    ): void
    {
        /** @var User $entity */
        $operationState->addToInsertionProcess($entity);

        $userReflection = new \ReflectionClass($entity);

        $dataForUsersTable = $this->objectConstructor->userToUsersTable($entity, $userReflection);
        $userId = $this->dataAccess->insertUsersTable($dataForUsersTable);
        /**
         */
        $entity->setId($userId);
        $profile = $entity->getProfile();
        $entityData = $this->objectConstructor->profileToProfilesTable($profile);

        $profileId = $this->dataAccess->insertProfilesTable($entityData['default:test.profiles'], $userId);
        $dnaId = $this->dataAccess->insertDnaTable($entityData['default:test.dna'], $userId);
        $emailId = $this->dataAccess->insertEmailsTable($entityData['default:test.emails'], $userId);

        $projects = $entity->getProjects();

        $projectsAssignmentsData = [];
        foreach ($entityData['default:test.projects'] as $key => $item) {
            $id = $this->dataAccess->insertProjectsTable($item);
            $projectsAssignmentsData[$key][':project_id'] = $id;
            $projects->get($key)->setId($id);
        }


        if ($projectsAssignmentsData) {
            $this->dataAccess->insertCollectionProjectAssignmentsTable($projectsAssignmentsData, $userId);
        }

        $this->objectConstructor->installIds($entity, [$profileId, $dnaId, $emailId]);
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @inheritDoc
     */
    public function update(object $user): void
    {
        // TODO: Implement update() method.
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @inheritDoc
     */
    public function delete(object $user): void
    {
        // TODO: Implement delete() method.
    }

    protected function operationForAnExternalEntity(
        object         $entity,
        array          &$insert,
        array          &$update,
        array          &$delete,
        MapperRegistry $mapperRegistry,
        OperationState $operationState
    ): void
    {
        // TODO: Implement operationForAnExternalEntity() method.
    }

}