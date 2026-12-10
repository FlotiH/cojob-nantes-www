<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Promo;
use App\Repository\PromoRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Each test run on a cancel transaction with the tearDown :
 * database is not corrupted.
 */
final class PromoRepositoryTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const REFERENCE_DAY = '2026-12-07';

    private EntityManagerInterface $em;
    private PromoRepository $repository;

    protected function setUp(): void
    {
        self::mockTime(self::REFERENCE_DAY.' 15:30:00');
        self::bootKernel();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;

        $repository = self::getContainer()->get(PromoRepository::class);
        self::assertInstanceOf(PromoRepository::class, $repository);
        $this->repository = $repository;

        $this->em->getConnection()->beginTransaction();
        $this->removeExistingPromos();
    }

    private function removeExistingPromos(): void
    {
        foreach ($this->repository->findAll() as $promo) {
            $this->em->remove($promo);
        }

        $this->em->flush();
        $this->em->clear();
    }

    protected function tearDown(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        $this->em->close();
        parent::tearDown();
    }

    public function testNoPromoReturnsTwoWeeksFromToday(): void
    {
        $period = $this->repository->findNextCosearchingPeriod();

        self::assertInstanceOf(\DateTimeImmutable::class, $period['start']);
        self::assertInstanceOf(\DateTimeImmutable::class, $period['end']);
        $this->assertPeriod($period, 0, 13);
    }

    public function testReturnedDatesAreAtMidnight(): void
    {
        $period = $this->repository->findNextCosearchingPeriod();

        self::assertSame('00:00:00', $period['start']->format('H:i:s'));
        self::assertSame('00:00:00', $period['end']->format('H:i:s'));
    }

    public function testPastPromosAreIgnored(): void
    {
        $this->createPromo('Ancienne', -20, -5);
        $this->createPromo('Récente', -4, -2);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 0, 13);
    }

    public function testSoftDeletedPromoIsIgnored(): void
    {
        $promo = $this->createPromo('Supprimée', -1, 30);

        $this->em->remove($promo); // Gedmo SoftDeleteable : renseigne deletedAt
        $this->em->flush();
        $this->em->clear();

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 0, 13);
    }

    public function testGapBeforeFuturePromoEndsTwoDaysBeforeItsStart(): void
    {
        $this->createPromo('Future', 7, 11);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 0, 5);
    }

    public function testPromoStartingInThreeDaysLeavesTwoFreeDays(): void
    {
        $this->createPromo('Future', 3, 10);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 0, 1);
    }

    public function testPromoStartingInTwoDaysLeavesOnlyTodayFree(): void
    {
        $this->createPromo('Future', 2, 10);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 0, 0);
    }

    public function testPromoStartingTomorrowDoesNotReturnInvertedPeriod(): void
    {
        $this->createPromo('Demain', 1, 5);

        $period = $this->repository->findNextCosearchingPeriod();

        self::assertLessThanOrEqual($period['end'], $period['start'], 'La période retournée est inversée.');
        $this->assertPeriod($period, 7, 20);
    }

    public function testOngoingPromoPushesPeriodTwoDaysAfterItsEnd(): void
    {
        $this->createPromo('En cours', -5, 5);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 7, 20);
    }

    public function testPromoStartingTodayPushesPeriodTwoDaysAfterItsEnd(): void
    {
        $this->createPromo('Aujourd\'hui', 0, 3);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 5, 18);
    }

    public function testPromoEndingTodayPushesPeriodToInTwoDays(): void
    {
        $this->createPromo('Finit aujourd\'hui', -3, 0);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 2, 15);
    }

    public function testGapBetweenOngoingPromoAndNextPromo(): void
    {
        $this->createPromo('En cours', -5, 5);   // curseur -> D+7
        $this->createPromo('Suivante', 20, 25);  // fin du trou -> D+18

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 7, 18);
    }

    public function testMinimalGapBetweenTwoPromosIsOneDay(): void
    {
        $this->createPromo('A', 0, 5);   // curseur -> D+7
        $this->createPromo('B', 9, 12);  // fin du trou -> D+7

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 7, 7);
    }

    public function testGapShorterThanBufferIsSkipped(): void
    {
        $this->createPromo('A', 0, 5);   // curseur -> D+7
        $this->createPromo('B', 7, 10);  // commence au curseur : pas de trou

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 12, 25);
    }

    public function testGapOneDayShorterThanMinimumIsSkipped(): void
    {
        $this->createPromo('A', 0, 5);   // curseur -> D+7
        $this->createPromo('B', 8, 10);  // trou impossible : D+7 .. D+6

        $period = $this->repository->findNextCosearchingPeriod();

        self::assertLessThanOrEqual($period['end'], $period['start'], 'La période retournée est inversée.');
        $this->assertPeriod($period, 12, 25);
    }

    public function testAdjacentPromosCreateNoGap(): void
    {
        $this->createPromo('A', 0, 5);
        $this->createPromo('B', 6, 10);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 12, 25);
    }

    public function testOverlappingPromosCreateNoGap(): void
    {
        $this->createPromo('A', 0, 10);
        $this->createPromo('B', 5, 20);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 22, 35);
    }

    public function testPromoContainedInAnotherDoesNotShortenCoverage(): void
    {
        $this->createPromo('A', 0, 20);
        $this->createPromo('B', 5, 8);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 22, 35);
    }

    public function testFirstGapIsReturnedWhenSeveralGapsExist(): void
    {
        $this->createPromo('A', 0, 3);    // curseur -> D+5
        $this->createPromo('B', 15, 18);
        $this->createPromo('C', 30, 35);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 5, 13);
    }

    public function testAfterLastPromoReturnsTwoWeeksFromBufferedEnd(): void
    {
        $this->createPromo('A', 0, 3);   // curseur -> D+5
        $this->createPromo('B', 4, 10);  // curseur -> D+12

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 12, 25);
    }

    public function testResultFollowsTheClock(): void
    {
        $this->createPromo('Future', 10, 20);

        // On avance l'horloge à D+5 : la promo commence maintenant dans 5 jours
        $this->moveClockTo(5);

        // Début = D+5 (nouvel "aujourd'hui"), fin = début de la promo (D+10) - 2 jours
        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 5, 8);
    }

    public function testPromoBecomesPastWhenClockAdvances(): void
    {
        $this->createPromo('Courte', 0, 3);

        // À D+4, la promo est terminée : plus rien ne bloque
        $this->moveClockTo(4);

        $this->assertPeriod($this->repository->findNextCosearchingPeriod(), 4, 17);
    }

    public function testTimeOfDayDoesNotAffectResult(): void
    {
        $this->createPromo('En cours', -2, 2);

        $this->moveClockTo(0, '23:59:59');
        $late = $this->repository->findNextCosearchingPeriod();

        $this->moveClockTo(0, '00:00:01');
        $early = $this->repository->findNextCosearchingPeriod();

        self::assertSame($early['start']->format('Y-m-d'), $late['start']->format('Y-m-d'));
        self::assertSame($early['end']->format('Y-m-d'), $late['end']->format('Y-m-d'));
        $this->assertPeriod($late, 4, 17);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function day(int $offset): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::REFERENCE_DAY)->modify(\sprintf('%+d days', $offset));
    }

    private function moveClockTo(int $offset, string $time = '09:00:00'): void
    {
        self::mockTime($this->day($offset)->format('Y-m-d').' '.$time);
    }

    private function createPromo(string $name, int $startOffset, int $endOffset): Promo
    {
        $promo = new Promo()
            ->setName($name)
            ->setStart(\DateTime::createFromImmutable($this->day($startOffset)))
            ->setEnd(\DateTime::createFromImmutable($this->day($endOffset)))
            ->setRegisteringStart(\DateTime::createFromImmutable($this->day($startOffset)))
            ->setRegisteringEnd(\DateTime::createFromImmutable($this->day($endOffset)));

        $this->em->persist($promo);
        $this->em->flush();

        return $promo;
    }

    /**
     * @param array{start: \DateTimeImmutable, end: \DateTimeImmutable} $period
     */
    private function assertPeriod(array $period, int $expectedStartOffset, int $expectedEndOffset): void
    {
        self::assertSame(
            $this->day($expectedStartOffset)->format('Y-m-d'),
            $period['start']->format('Y-m-d'),
            'Date de début inattendue.'
        );
        self::assertSame(
            $this->day($expectedEndOffset)->format('Y-m-d'),
            $period['end']->format('Y-m-d'),
            'Date de fin inattendue.'
        );
    }
}
