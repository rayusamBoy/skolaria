<?php

declare(strict_types=1);

use Tests\Support\DomainIdentificationTestCase;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');
uses(DomainIdentificationTestCase::class)->in('Feature/Tenancy/Identification/Domain/Bootstrap');
