<?php

namespace App\Exceptions;

/** Nota (chave da NFC-e) já lançada ou aguardando revisão: não vale tentar outra leitura. */
class NotaRepetida extends FalhaLeitura
{
    public function __construct()
    {
        parent::__construct('Esta nota (chave da NFC-e) já foi lançada ou está aguardando revisão.');
    }
}
