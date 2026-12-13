<?php

namespace App\Domain\Parcels;

/** Made-up but plausible Filipino names and addresses for fake data. Never real people. */
final class FakeNames
{
    private const FIRST = ['Juan', 'Maria', 'Jose', 'Ana', 'Antonio', 'Rosario', 'Pedro', 'Teresita', 'Manuel', 'Corazon', 'Ramon', 'Lourdes', 'Eduardo', 'Josefina', 'Roberto', 'Remedios', 'Fernando', 'Cristina', 'Ricardo', 'Gloria', 'Andres', 'Liza', 'Danilo', 'Marites', 'Rogelio', 'Erlinda', 'Arnel', 'Jocelyn', 'Noel', 'Mylene'];

    private const LAST = ['Dela Cruz', 'Santos', 'Reyes', 'Garcia', 'Mendoza', 'Bautista', 'Villanueva', 'Ramos', 'Aquino', 'Castillo', 'Rivera', 'Gonzales', 'Fernandez', 'Lopez', 'Torres', 'Navarro', 'Domingo', 'Salazar', 'Mercado', 'Aguilar', 'Pascual', 'Soriano', 'Valdez', 'De Leon', 'Manalo', 'Gutierrez', 'Tolentino', 'Del Rosario', 'Cruz', 'Ocampo'];

    private const MIDDLE = ['A.', 'B.', 'C.', 'D.', 'E.', 'F.', 'G.', 'L.', 'M.', 'P.', 'R.', 'S.', 'T.', 'V.'];

    private const BUSINESS = ['Realty Corp.', 'Development Inc.', 'Holdings Inc.', 'Trading', 'Enterprises', 'Land Inc.', 'Properties Corp.'];

    private const STREETS = ['Rizal St.', 'Mabini St.', 'Bonifacio Ave.', 'Luna St.', 'Del Pilar St.', 'Aguinaldo St.', 'Quezon Ave.', 'Burgos St.', 'Jacinto St.', 'Magsaysay Blvd.'];

    public static function person(): string
    {
        return self::pick(self::FIRST).' '.self::pick(self::MIDDLE).' '.self::pick(self::LAST);
    }

    public static function company(): string
    {
        return self::pick(self::LAST).' '.self::pick(self::BUSINESS);
    }

    public static function address(): string
    {
        return random_int(1, 300).' '.self::pick(self::STREETS);
    }

    /** @param list<string> $items */
    private static function pick(array $items): string
    {
        return $items[array_rand($items)];
    }
}
