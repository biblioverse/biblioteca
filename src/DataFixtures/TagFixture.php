<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Tag;
use App\Entity\TagKind;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

/**
 * The audience of the books for adults (Moby Dick): the child user may not see them (see UserFixture).
 * The kinds come from the migrations.
 */
class TagFixture extends Fixture
{
    public const string ADULTS = 'Adults';
    public const string ALL_AGES = 'All Ages';

    /** Tags the tests must not delete */
    public const array NAME_KEYS = ['adults', 'all ages'];

    public static function audience(ObjectManager $manager): TagKind
    {
        $kind = $manager->getRepository(TagKind::class)->findOneBy(['name' => 'Audience']);
        if (!$kind instanceof TagKind) {
            throw new \RuntimeException('The Audience kind is created by the migrations');
        }

        return $kind;
    }

    public function load(ObjectManager $manager): void
    {
        foreach ([self::ADULTS, self::ALL_AGES] as $name) {
            $manager->persist(new Tag($name, self::audience($manager)));
        }
        $manager->flush();
    }
}
