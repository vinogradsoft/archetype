<?php
declare(strict_types=1);

namespace Archetype\V1\User;

class Email
{

    private string $email;
    private EmailId $id;

    /**
     * @param string $email
     * @param EmailId $id
     */
    public function __construct(string $email, EmailId $id)
    {
        $this->email = $email;
        $this->id = $id;
    }

    public function toVarDump()
    {
        return implode('<br>',[
            '<b>email</b>: '. $this->email ,
            '<b>email id</b>: ' . $this->id->get() ,
        ]);
    }

    /**
     * @return string
     */
    public function getEmail(): string
    {
        return $this->email;
    }

    /**
     * @return EmailId
     */
    public function getId(): EmailId
    {
        return clone $this->id;
    }

}