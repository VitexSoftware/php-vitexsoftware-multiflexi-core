<?php

declare(strict_types=1);

/**
 * This file is part of the MultiFlexi package
 *
 * https://multiflexi.eu/
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Test\MultiFlexi;

use MultiFlexi\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MultiFlexi\Company::isValidLogo
 */
class CompanyLogoTest extends TestCase
{
    /**
     * @dataProvider validProvider
     */
    #[DataProvider('validProvider')]
    public function testValid(string $logo): void
    {
        $this->assertTrue(Company::isValidLogo($logo));
    }

    /**
     * @dataProvider invalidProvider
     */
    #[DataProvider('invalidProvider')]
    public function testInvalid(?string $logo): void
    {
        $this->assertFalse(Company::isValidLogo($logo));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validProvider(): array
    {
        return [
            'png data uri' => ['data:image/png;base64,iVBORw0KGgo='],
            'svg data uri' => ['data:image/svg+xml;base64,PHN2Zz48L3N2Zz4='],
            'https url' => ['https://example.com/logo.png'],
            'relative path' => ['images/company.svg'],
        ];
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function invalidProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'blank' => ['  '],
            'quote pair' => ["''"],
            'double quote pair' => ['""'],
            'plain text' => ['logo'],
            'non-image data uri' => ['data:text/html;base64,PGI+'],
        ];
    }
}
