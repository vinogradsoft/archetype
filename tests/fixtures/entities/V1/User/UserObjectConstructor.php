<?php
declare(strict_types=1);

namespace Archetype\V1\User;

use Archetype\Foundation\AbstractMapper;
use Archetype\Foundation\AbstractObjectConstructor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Validator\ValidationSensor;
use ReflectionClass;

/**
 */
class UserObjectConstructor extends AbstractObjectConstructor
{

    private static User $userPrototype;
    private static Profile $profilePrototype;
    private static Email $emailPrototype;
    private static DnaLazy $dnaLazyPrototype;
    private static ProjectsLazy $projectsPrototype;
    private static Project $projectPrototype;

    /**
     * WARNING! This is a generated constructor.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param MapperRegistry $mapperRegistry
     * @param array $converters
     */
    public function __construct(
        MapperRegistry   $mapperRegistry,
        array            $converters = []
    )
    {
        parent::__construct($mapperRegistry, $converters);
        if (empty(self::$userPrototype)) {
            self::$userPrototype = unserialize(sprintf('O:%d:"%s":0:{}', 22, 'Archetype\V1\User\User'));
        }
        if (empty(self::$profilePrototype)) {
            self::$profilePrototype = unserialize(sprintf('O:%d:"%s":0:{}', 25, 'Archetype\V1\User\Profile'));
        }
        if (empty(self::$emailPrototype)) {
            self::$emailPrototype = unserialize(sprintf('O:%d:"%s":0:{}', 23, 'Archetype\V1\User\Email'));
        }
        if (empty(self::$dnaLazyPrototype)) {
            self::$dnaLazyPrototype = unserialize(sprintf('O:%d:"%s":0:{}', 25, 'Archetype\V1\User\DnaLazy'));
        }
        if (empty(self::$projectsPrototype)) {
            self::$projectsPrototype = unserialize(sprintf('O:%d:"%s":0:{}', 30, 'Archetype\V1\User\ProjectsLazy'));
        }
        if (empty(self::$projectPrototype)) {
            self::$projectPrototype = unserialize(sprintf('O:%d:"%s":0:{}', 25, 'Archetype\V1\User\Project'));
        }
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param array $row
     * @param AbstractMapper $mapper
     * @return User
     * @throws \ReflectionException
     */
    public function buildForUser(array $row, AbstractMapper $mapper): User
    {
        $userData = $row[User::class][0] ?? throw  new \RuntimeException('Обязательное поле отсутствует. Ошибка маппинга проверьте xml');
        $user = clone self::$userPrototype;
        $userReflection = new ReflectionClass($user);

        $userReflection->getProperty('id')->setValue(
            $user,
            $id = $userData['id'] ?? throw new \RuntimeException('Обязательное поле отсутствует. Ошибка маппинга проверьте xml')
        );

        $userReflection->getProperty('username')->setValue(
            $user,
            $username = $userData['username'] ?? throw  new \RuntimeException('')
        );

        $userReflection->getProperty('uuid')->setValue(
            $user,
            $uuid = $userData['uuid'] ?? throw  new \RuntimeException('')
        );

        $userReflection->getProperty('password')->setValue(
            $user,
            $password = $this->createPassword($userData['password_hash'] ?? throw  new \RuntimeException(''))
        );

        if (!empty($userData['profile_id'])) {

            $profile = clone self::$profilePrototype;
            $profileReflection = new ReflectionClass($profile);

            $profileReflection->getProperty('id')->setValue(
                $profile,
                $profileId = $userData['profile_id']
            );

            $profileReflection->getProperty('user')->setValue(
                $profile,
                $user
            );

            $profileReflection->getProperty('name')->setValue(
                $profile,
                $name = $userData['name'] ?? throw  new \RuntimeException('')
            );

            if (!empty($userData['age'])) {
                $profileReflection->getProperty('age')->setValue(
                    $profile,
                    $age = $this->createAge($userData['age'])
                );
            }

            $userReflection->getProperty('profile')->setValue(
                $user,
                $profile
            );
        }

        $emailData = $row[Email::class][0] ?? throw  new \RuntimeException('');
        $email = clone self::$emailPrototype;
        $emailReflection = new ReflectionClass($email);

        $emailReflection->getProperty('id')->setValue(
            $email,
            $emailId = $this->createEmailId($emailData['id'] ?? throw  new \RuntimeException(''))
        );

        $emailReflection->getProperty('email')->setValue(
            $email,
            $emailRaw = $emailData['email'] ?? throw  new \RuntimeException('')
        );

        $userReflection->getProperty('email')->setValue(
            $user,
            $email
        );

        $userReflection->getProperty('dna')->setValue(
            $user,
            $this->createDnaLazy($mapper, $id)
        );

        $userReflection->getProperty('projects')->setValue(
            $user,
            $this->createProjectsLazy($mapper, $id)
        );

        return $user;
    }

    /**
     * @param object $user
     * @param ReflectionClass $userReflection
     * @return array
     * @throws \ReflectionException
     */
    public function userToUsersTable(object $user, ReflectionClass $userReflection): array
    {
        $defaultTestUsers = [];
        /**
         */
        $defaultTestUsers[':id'] = $userReflection->getProperty('id')->getValue($user);
        $defaultTestUsers[':username'] = $userReflection->getProperty('username')->getValue($user);
        $defaultTestUsers[':uuid'] = $userReflection->getProperty('uuid')->getValue($user);
        $password = $userReflection->getProperty('password')->getValue($user);

        $passwordReflection = new ReflectionClass($password);
        $defaultTestUsers[':password_hash'] = $passwordReflection->getProperty('password')->getValue($password);
        return $defaultTestUsers;
    }

    /**
     * @param Profile $profile
     * @return array
     */
    public function profileToProfilesTable(Profile $profile): array
    {
        $defaultTestProfiles[':name'] = $profile->getName();
        $defaultTestProfiles[':age'] = $profile->getAge()->getAge();
        return $defaultTestProfiles;
    }


    /**
     * @param object $user
     * @param ReflectionClass $userReflection
     * @return Dna
     * @throws \ReflectionException
     */
    public function getDna(object $user, ReflectionClass $userReflection): Dna
    {
        return $userReflection->getProperty('dna')->getValue($user);
    }

    public function dnaToDnaTable(object $user, ReflectionClass $userReflection)
    {

    }

    /**
     * @param object $user
     * @return array
     * @throws \ReflectionException
     */
    public function entityToDatabase(object $user): array
    {
        $defaultTestUsers = [];
        $userReflection = new ReflectionClass($user);
        $defaultTestUsers[':id'] = $userReflection->getProperty('id')->getValue($user);
        $defaultTestUsers[':username'] = $userReflection->getProperty('username')->getValue($user);
        $defaultTestUsers[':uuid'] = $userReflection->getProperty('uuid')->getValue($user);
        $password = $userReflection->getProperty('password')->getValue($user);

        $passwordReflection = new ReflectionClass($password);
        $defaultTestUsers[':password_hash'] = $passwordReflection->getProperty('password')->getValue($password);

        $dna = $userReflection->getProperty('dna')->getValue($user);
        $dnaReflection = new ReflectionClass($dna);
        $defaultTestDna[':id'] = $dnaReflection->getProperty('id')->getValue($dna);
        $defaultTestDna[':user_id'] = $dnaReflection->getProperty('userId')->getValue($dna);
        $defaultTestDna[':dna_chains'] = $dnaReflection->getProperty('dnaChains')->getValue($dna);

        $email = $userReflection->getProperty('email')->getValue($user);
        $emailReflection = new ReflectionClass($email);
        $defaultTestEmails[':id'] = $emailReflection->getProperty('id')->getValue($email);
        $defaultTestEmails[':email'] = $emailReflection->getProperty('email')->getValue($email);

        $profile = $userReflection->getProperty('profile')->getValue($user);
        $profileReflection = new ReflectionClass($profile);
        $defaultTestProfiles[':user_id'] = $profileReflection->getProperty('userId')->getValue($profile);
        $defaultTestProfiles[':id'] = $profileReflection->getProperty('id')->getValue($profile);
        $defaultTestProfiles[':name'] = $profileReflection->getProperty('name')->getValue($profile);
        $age = $profileReflection->getProperty('age')->getValue($profile);

        $ageReflection = new ReflectionClass($age);
        $defaultTestProfiles[':age'] = $ageReflection->getProperty('age')->getValue($age);
        $projects = $userReflection->getProperty('projects')->getValue($user);
        $projectsGenerator = $projects->getGenerator(static function ($key, $value) {
            $projectReflection = new ReflectionClass($value);
            return [
                $key => [
                    ':id' => $projectReflection->getProperty('id')->getValue($value),
                    ':name' => $projectReflection->getProperty('name')->getValue($value),
                    ':description' => $projectReflection->getProperty('description')->getValue($value),
                ]
            ];
        });

        return [
            'default:test.users' => $defaultTestUsers,
            'default:test.dna' => $defaultTestDna,
            'default:test.emails' => $defaultTestEmails,
            'default:test.profiles' => $defaultTestProfiles,
            'default:test.projects' => $projectsGenerator,
        ];
    }

    public function installIds(object $user, array $ids): void
    {

    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param AbstractMapper $mapper
     * @param int $userId
     * @return DnaLazy
     * @throws \ReflectionException
     */
    private function createDnaLazy(AbstractMapper $mapper, int $userId): DnaLazy
    {
        $dna = clone self::$dnaLazyPrototype;
        $dnaReflection = new ReflectionClass($dna);
        $dnaReflection->getProperty('loader2546846')->setValue($dna, $mapper);
        $dnaReflection->getProperty('filedValue2546846')->setValue($dna, $userId);
        return $dna;
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param DnaLazy $dna
     * @param array $row
     * @return void
     */
    public function hydrateDna(DnaLazy $dna, array $row): void
    {
        $values = $row[DnaLazy::class][0] ?? throw new \RuntimeException('');
        $dnaReflection = new ReflectionClass($dna);
        $dnaReflection->getProperty('loader2546846')->setValue($dna, null);
        $dnaReflection->getProperty('filedValue2546846')->setValue($dna, null);
        $dnaReflection = $dnaReflection->getParentClass();

        $dnaReflection->getProperty('id')->setValue(
            $dna,
            $id = $values['id'] ?? throw new \RuntimeException('')
        );

        $dnaReflection->getProperty('userId')->setValue(
            $dna,
            $userId = $values['user_id'] ?? throw new \RuntimeException('')
        );

        $dnaReflection->getProperty('dnaChains')->setValue(
            $dna,
            $dnaChains = $values['dna_chains'] ?? throw new \RuntimeException('')
        );
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param AbstractMapper $mapper
     * @param int $userId
     * @return ProjectsLazy
     * @throws \ReflectionException
     */
    public function createProjectsLazy(AbstractMapper $mapper, int $userId): ProjectsLazy
    {
        $projects = clone self::$projectsPrototype;
        $dnaReflection = new ReflectionClass($projects);
        $dnaReflection->getProperty('mapper')->setValue($projects, $mapper);
        $dnaReflection->getProperty('predicate')->setValue($projects, $userId);
        return $projects;
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param ProjectsLazy $projectsLazy
     * @param array $rawData
     * @param AbstractMapper $mapper
     * @return void
     * @throws \ReflectionException
     */
    public function hydrateProjectsLazy(ProjectsLazy $projectsLazy, array $rawData, AbstractMapper $mapper): void
    {
        $rows = $rawData[ProjectsLazy::class] ?? throw new \RuntimeException('');
        $projectsLazyReflection = new ReflectionClass($projectsLazy);
        $projectsLazyReflection->getProperty('mapper')->setValue($projectsLazy, null);
        $projectsLazyReflection->getProperty('predicate')->setValue($projectsLazy, null);
        foreach ($rows as $index => $row) {
            $project = $this->buildForProject([Project::class => [$row]], $mapper);
            $projectsLazy->set($index, $project);
        }
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param array $row
     * @param AbstractMapper $mapper
     * @return Project
     * @throws \ReflectionException
     */
    public function buildForProject(array $row, AbstractMapper $mapper): Project
    {
        $values = $row[Project::class][0] ?? throw new \RuntimeException('');
        $project = clone self::$projectPrototype;
        $projectReflection = new ReflectionClass($project);

        $projectReflection->getProperty('id')->setValue(
            $project,
            $id = $values['id'] ?? throw new \RuntimeException('')
        );

        $projectReflection->getProperty('name')->setValue(
            $project,
            $name = $values['name'] ?? throw new \RuntimeException('')
        );

        $projectReflection->getProperty('description')->setValue(
            $project,
            $description = $values['description'] ?? null
        );
        return $project;
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param string $passwordHash
     * @return Password
     */
    private function createPassword(string $passwordHash): Password
    {
        return new Password($passwordHash);
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param int $age
     * @return Age
     */
    private function createAge(int $age): Age
    {
        return new Age($age);
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param int $id
     * @return EmailId
     */
    private function createEmailId(int $id): EmailId
    {
        return new EmailId($id);
    }

}