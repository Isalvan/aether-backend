<?php

namespace Flowt\Imports;

use RuntimeException;

/** Señal interna para revertir también las transacciones anidadas de las acciones. */
class DryRunCompleted extends RuntimeException {}
