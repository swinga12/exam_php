<?php

namespace App\Controller;

use App\Entity\Client;
use App\Entity\Reservation;
use App\Entity\Room;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

class BookingController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(EntityManagerInterface $em): Response
    {
        $rooms = $em->getRepository(Room::class)->findAll();

        if (!$rooms) {
            $seed = [
                ['Salle Horizon', 'Salle de réunion', 12, 750, 'https://images.unsplash.com/photo-1497366754035-f200968a6e72?auto=format&fit=crop&w=900&q=80'],
                ['Studio Créatif', 'Atelier', 8, 550, 'https://images.unsplash.com/photo-1497366811353-6870744d04b2?auto=format&fit=crop&w=900&q=80'],
                ['Salle Prestige', 'Conférence', 30, 1400, 'https://images.unsplash.com/photo-1517502884422-41eaead166d4?auto=format&fit=crop&w=900&q=80'],
            ];
            foreach ($seed as [$name, $type, $capacity, $price, $image]) {
                $room = (new Room())->setName($name)->setType($type)->setCapacity($capacity)->setPricePerHour($price)->setImage($image);
                $em->persist($room);
            }
            $em->flush();
            $rooms = $em->getRepository(Room::class)->findAll();
        }

        $availability = [];
        $now = new \DateTimeImmutable();
        foreach ($rooms as $room) {
            $conflict = $em->createQueryBuilder()
                ->select('r')
                ->from(Reservation::class, 'r')
                ->where('r.room = :room')
                ->andWhere('r.status != :cancelled')
                ->andWhere('r.endDate > :now')
                ->setParameter('room', $room)
                ->setParameter('cancelled', 'cancelled')
                ->setParameter('now', $now)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
            $availability[$room->getId()] = $conflict === null;
        }

        return $this->render('booking/index.html.twig', [
            'rooms' => $rooms,
            'availability' => $availability,
        ]);
    }

    #[Route('/rooms/{id}/reserve', name: 'app_reserve', methods: ['POST'])]
    public function reserve(int $id, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('reservation-' . $id, (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Votre session a expiré. Veuillez réessayer.');
            return $this->redirectToRoute('app_home');
        }
        $room = $em->getRepository(Room::class)->find($id);
        if (!$room) {
            throw $this->createNotFoundException();
        }
        $fullName = trim((string) $request->request->get('fullName'));
        $email = trim((string) $request->request->get('email'));
        $phone = trim((string) $request->request->get('phone'));
        $start = $request->request->get('startDate');
        $end = $request->request->get('endDate');

        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$start || !$end) {
            $this->addFlash('error', 'Veuillez renseigner tous les champs obligatoires.');
            return $this->redirectToRoute('app_home');
        }

        try {
            $startDate = new \DateTimeImmutable($start);
            $endDate = new \DateTimeImmutable($end);
        } catch (\Exception $e) {
            $this->addFlash('error', 'Les dates saisies sont invalides.');
            return $this->redirectToRoute('app_home');
        }

        if ($startDate < new \DateTimeImmutable() || $endDate <= $startDate) {
            $this->addFlash('error', 'Vérifiez les dates de votre réservation.');
            return $this->redirectToRoute('app_home');
        }

        $conflict = $em->createQueryBuilder()
            ->select('r')
            ->from(Reservation::class, 'r')
            ->where('r.room = :room')
            ->andWhere('r.status != :cancelled')
            ->andWhere('r.startDate < :end AND r.endDate > :start')
            ->setParameter('room', $room)
            ->setParameter('cancelled', 'cancelled')
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if ($conflict) {
            $this->addFlash('error', 'Cette salle est déjà réservée sur ce créneau.');
            return $this->redirectToRoute('app_home');
        }

        $client = $em->getRepository(Client::class)->findOneBy(['email' => $email]);
        if (!$client) {
            $client = (new Client())->setFullName($fullName)->setEmail($email)->setPhone($phone);
            $em->persist($client);
        }

        $hours = max(1, ($endDate->getTimestamp() - $startDate->getTimestamp()) / 3600);
        $reservation = (new Reservation())
            ->setClient($client)
            ->setRoom($room)
            ->setStartDate($startDate)
            ->setEndDate($endDate)
            ->setStatus('pending')
            ->setTotalPrice(round($room->getPricePerHour() * $hours, 2));

        $em->persist($reservation);
        $em->flush();
        $this->addFlash('success', 'Réservation envoyée avec succès.');
        return $this->redirectToRoute('app_home');
    }

    #[Route('/admin', name: 'app_admin', methods: ['GET'])]
    public function admin(EntityManagerInterface $em): Response
    {
        return $this->render('booking/admin.html.twig', [
            'rooms' => $em->getRepository(Room::class)->findAll(),
            'reservations' => $em->getRepository(Reservation::class)->findBy([], ['id' => 'DESC']),
            'clients' => $em->getRepository(Client::class)->findBy([], ['id' => 'DESC']),
        ]);
    }

    #[Route('/admin/rooms', name: 'app_admin_room_create', methods: ['POST'])]
    public function createRoom(Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('create-room', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            $this->addFlash('error', 'Le nom de la salle est obligatoire.');
            return $this->redirectToRoute('app_admin');
        }
        $room = (new Room())
            ->setName($name)
            ->setType(trim((string) $request->request->get('type')) ?: 'Salle')
            ->setCapacity(max(1, (int) $request->request->get('capacity')))
            ->setPricePerHour(max(0, (float) $request->request->get('price')))
            ->setImage(trim((string) $request->request->get('image')) ?: null);
        $em->persist($room);
        $em->flush();
        $this->addFlash('success', 'Salle ajoutée.');
        return $this->redirectToRoute('app_admin');
    }

    #[Route('/admin/rooms/{id}/edit', name: 'app_admin_room_edit', methods: ['POST'])]
    public function editRoom(int $id, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('edit-room-' . $id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $room = $em->getRepository(Room::class)->find($id);
        if (!$room) {
            throw $this->createNotFoundException();
        }

        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            $this->addFlash('error', 'Le nom de la salle est obligatoire.');
            return $this->redirectToRoute('app_admin');
        }

        $room
            ->setName($name)
            ->setType(trim((string) $request->request->get('type')) ?: 'Salle')
            ->setCapacity(max(1, (int) $request->request->get('capacity')))
            ->setPricePerHour(max(0, (float) $request->request->get('price')))
            ->setImage(trim((string) $request->request->get('image')) ?: null);
        $em->flush();
        $this->addFlash('success', 'Salle modifiée.');
        return $this->redirectToRoute('app_admin');
    }

    #[Route('/admin/reservations/{id}/{status}', name: 'app_admin_status', methods: ['POST'])]
    public function status(int $id, string $status, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('reservation-status-' . $id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $reservation = $em->getRepository(Reservation::class)->find($id);
        if (!$reservation) {
            throw $this->createNotFoundException();
        }
        if (!in_array($status, ['confirmed', 'cancelled'], true)) {
            throw $this->createNotFoundException();
        }
        $reservation->setStatus($status);
        $em->flush();
        $this->addFlash('success', $status === 'confirmed' ? 'Réservation confirmée.' : 'Réservation annulée.');
        return $this->redirectToRoute('app_admin');
    }

    #[Route('/admin/rooms/{id}/delete', name: 'app_admin_room_delete', methods: ['POST'])]
    public function deleteRoom(int $id, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('delete-room-' . $id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $room = $em->getRepository(Room::class)->find($id);
        if (!$room) {
            throw $this->createNotFoundException();
        }
        $em->remove($room);
        $em->flush();
        $this->addFlash('success', 'Salle supprimée.');
        return $this->redirectToRoute('app_admin');
    }
}
