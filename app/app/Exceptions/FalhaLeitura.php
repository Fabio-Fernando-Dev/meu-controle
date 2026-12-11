<?php

namespace App\Exceptions;

use RuntimeException;

/** Falha esperada ao ler um envio; a mensagem é mostrada à pessoa. */
class FalhaLeitura extends RuntimeException {}
