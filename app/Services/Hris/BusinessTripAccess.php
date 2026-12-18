<?php

namespace App\Services\Hris;

/**
 * The rights of Business Trip for a HRIS user (the user, 09-12-2026: the module works as in the old HRIS app).
 * The data stays in the ESS databases (ess_master, ess_transaction): the HRIS screens call the old API (routes/api.php) through
 * LegacyEssController, for the signed-in HRIS user. HR grants menus and buttons in User Group as for every HRIS menu; this map turns
 * them into the action keys of the old app (hris_web.<ess|om>.<feature>.<action>), which config/access_routes.php asks for.
 * A key is [menu, button]: the button null means the menu may be opened.
 */
class BusinessTripAccess extends LegacyModuleAccess
{
    public const REQUEST = '/ess_dinas_reservation';

    public const OM = '/ess_transport_accommodation';

    /** Mobil Pool Request (18-12-2026): Office Management approves or rejects the requests for a pool car */
    public const POOL = '/ess_mobil_pool_request';

    /** the masters and settings: view = open the menu, create/edit/delete = Add/Edit/Delete */
    public const MASTERS = [
        'ess_dinas_trip_type' => '/ess_dinas_trip_type', 'ess_dinas_route_type' => '/ess_dinas_route_type', 'ess_dinas_request_type' => '/ess_dinas_request_type',
        'ess_expense' => '/ess_expense', 'ess_dinas_media' => '/ess_dinas_media', 'ess_dinas_metode_pembayaran' => '/ess_dinas_metode_pembayaran',
        'ess_dinas_kelas_maskapai' => '/ess_dinas_kelas_maskapai', 'ess_hotel' => '/ess_hotel', 'ess_dinas_room_type' => '/ess_dinas_room_type',
        'ess_hotel_stars' => '/ess_hotel_stars', 'ess_transport_type' => '/ess_transport_type', 'ess_transport_location_type' => '/ess_transport_location_type',
        'ess_transport_location' => '/ess_transport_location', 'ess_transport_operator' => '/ess_transport_operator',
        'dinas_target_access' => '/dinas_target_access', 'dinas_golden_ticket' => '/dinas_golden_ticket',
        'ess_mobil_pool' => '/ess_mobil_pool',
    ];

    /** the menus of the module: a lookup every Business Trip screen needs (null in access_routes) is open to each of them */
    public const MENUS = ['/ess_dinas_dashboard', self::REQUEST, self::OM, '/ess_dinas_purchase_report', self::POOL];

    /** the actions of the transactions (full key => [menu, button]); the buttons are the HRIS ones (Add, Edit, Delete, Approve, Post, Unpost, Upload, Export) */
    public const ACTIONS = [
        // Mobil Pool (18-12-2026): Office Management approves (picks the cars) or rejects
        'hris_web.om.ess_mobil_pool_request.view' => [self::POOL, null],
        'hris_web.om.ess_mobil_pool_request.approve' => [self::POOL, 'Approve'],

        'hris_web.om.ess_dinas_dashboard.view' => ['/ess_dinas_dashboard', null],
        'hris_web.om.ess_dinas_purchase_report.view' => ['/ess_dinas_purchase_report', null],
        'hris_web.om.ess_dinas_purchase_report.export' => ['/ess_dinas_purchase_report', 'Export'],

        // Business Trip Request (the employee side, as HR sees it)
        'hris_web.ess.ess_dinas_reservation.view' => [self::REQUEST, null],
        'hris_web.ess.ess_dinas_reservation.create' => [self::REQUEST, 'Add'],
        'hris_web.ess.ess_dinas_reservation.create_for_all' => [self::REQUEST, 'Add'],
        'hris_web.ess.ess_dinas_reservation.create_guest' => [self::REQUEST, 'Add'],
        'hris_web.ess.ess_dinas_reservation.edit' => [self::REQUEST, 'Edit'],
        'hris_web.ess.ess_dinas_reservation.reschedule' => [self::REQUEST, 'Edit'],
        'hris_web.ess.ess_dinas_reservation.confirm' => [self::REQUEST, 'Approve'],
        'hris_web.ess.ess_dinas_reservation.approve' => [self::REQUEST, 'Approve'],
        'hris_web.ess.ess_dinas_reservation.reject' => [self::REQUEST, 'Approve'],
        'hris_web.ess.ess_dinas_reservation.cancel' => [self::REQUEST, 'Delete'],
        'hris_web.ess.ess_dinas_reservation.refund' => [self::REQUEST, 'Unpost'],
        'hris_web.ess.ess_dinas_reservation.finish' => [self::REQUEST, 'Post'],
        'hris_web.ess.ess_dinas_reservation.book' => [self::OM, 'Edit'],
        'hris_web.ess.ess_dinas_reservation.issue' => [self::OM, 'Post'],

        // Office Management: trips created by OM for others or for candidates
        'hris_web.om.om_dinas_reservation.view' => [self::OM, null],
        'hris_web.om.om_dinas_reservation.create' => [self::OM, 'Add'],
        'hris_web.om.om_dinas_reservation.book' => [self::OM, 'Edit'],
        'hris_web.om.om_dinas_reservation.approve' => [self::OM, 'Approve'],
        'hris_web.om.om_dinas_reservation.reject' => [self::OM, 'Approve'],

        // Accommodation & Transport (OM books, issues and closes)
        'hris_web.om.ess_transport_accommodation.view' => [self::OM, null],
        'hris_web.om.ess_transport_accommodation.book' => [self::OM, 'Edit'],
        'hris_web.om.ess_transport_accommodation.edit' => [self::OM, 'Edit'],
        'hris_web.om.ess_transport_accommodation.create_room' => [self::OM, 'Add'],
        'hris_web.om.ess_transport_accommodation.issue' => [self::OM, 'Post'],
        'hris_web.om.ess_transport_accommodation.close_trip' => [self::OM, 'Post'],
        'hris_web.om.ess_transport_accommodation.cancel' => [self::OM, 'Delete'],
        'hris_web.om.ess_transport_accommodation.cancel_trip' => [self::OM, 'Delete'],
    ];
}
