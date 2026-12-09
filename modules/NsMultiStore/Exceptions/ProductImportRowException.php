<?php

namespace Modules\NsMultiStore\Exceptions;

use Exception;

class ProductImportRowException extends Exception
{
    public function __construct(
        public string $column,
        public string $rawValue,
        string $reason
    ) {
        parent::__construct( $reason );
    }
}
