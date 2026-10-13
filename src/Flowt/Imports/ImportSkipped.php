<?php

namespace Flowt\Imports;

use RuntimeException;

/** Rechazo de un documento de origen, nunca de un error de persistencia. */
class ImportSkipped extends RuntimeException {}
