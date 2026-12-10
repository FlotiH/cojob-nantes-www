<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Promo;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Clock\ClockInterface;

/**
 * @extends ServiceEntityRepository<Promo>
 */
class PromoRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($registry, Promo::class);
    }

    /**
     * @return Promo[] Returns an array of open Promo
     */
    public function findOpenPromos(): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.registeringStart <= :date')
            ->andWhere('p.registeringEnd >= :date')
            ->andWhere('p.helloAssoFormLink IS NOT NULL')
            ->setParameter('date', \DateTime::createFromInterface($this->clock->now()))
            ->orderBy('p.start', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Promo[] Returns an array of available Promo
     */
    public function findAvailablePromos(): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.helloAssoFormLink IS NOT NULL')
            ->andWhere('p.registeringStart <= :date')
            ->andWhere('p.registeringEnd >= :date')
            ->setParameter('date', \DateTime::createFromInterface($this->clock->now()))
            ->orderBy('p.start', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Promo[] Returns an array of not yet available Promo
     */
    public function findNotAvailablePromos(): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.start >= :date')
            ->andWhere('p.registeringStart >= :date')
            ->setParameter('date', \DateTime::createFromInterface($this->clock->now()))
            ->orderBy('p.start', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Promo[] Returns an array of n elements of next Promo
     */
    public function findNextPromos(int $limit = 2): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.start >= :date')
            ->setParameter('date', \DateTime::createFromInterface($this->clock->now()))
            ->orderBy('p.start', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Return next cosearching period (period without promo).
     *
     * @return array{start: \DateTimeImmutable, end: \DateTimeImmutable}
     */
    public function findNextCosearchingPeriod(): array
    {
        $cursor = $this->clock->now()->setTime(0, 0);

        /** @var Promo[] $promos */
        $promos = $this->createQueryBuilder('p')
            ->where('p.end >= :from')
            ->setParameter('from', $cursor, Types::DATE_IMMUTABLE)
            ->orderBy('p.start', 'ASC')
            ->addOrderBy('p.end', 'ASC')
            ->getQuery()
            ->getResult();

        foreach ($promos as $promo) {
            $promoStart = \DateTimeImmutable::createFromInterface($promo->getStart())->setTime(0, 0);
            $promoEnd = \DateTimeImmutable::createFromInterface($promo->getEnd())->setTime(0, 0);

            if ($promoStart->modify('-2 days') >= $cursor) {
                return [
                    'start' => $cursor,
                    'end' => $promoStart->modify('-2 days'),
                ];
            }

            $dayAfter = $promoEnd->modify('+2 days');
            if ($dayAfter > $cursor) {
                $cursor = $dayAfter;
            }
        }

        // no more promo, cursor and cursor + 13 days
        return ['start' => $cursor, 'end' => $cursor->modify('+13 days')];
    }
}
