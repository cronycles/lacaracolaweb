<?php

declare(strict_types=1);

// Apartment static configuration
// All stable, non-dynamic content that does not need DB storage lives here.
// Dynamic data (availability, pricing, bookings, guests) is in the database.

return [

    // --- Branding ---
    // Public brand name shown across the website.
    'name' => 'La Caracola',
    // Short marketing sentence used in hero/meta contexts.
    'tagline' => 'A due passi dal mare — Andora, Liguria',
    // Contact email shown in public and used for booking requests.
    'email' => env('APARTMENT_EMAIL', 'info@lacaracolaandora.com'),
    // Contact phone shown in public pages/footer.
    'phone' => env('APARTMENT_PHONE', ''),

    // --- Address ---
    'address' => [
        // Street and civic number of the apartment.
        'street' => 'Via Aurelia 64',
        // City/locality.
        'city' => 'Andora',
        // Province/area code.
        'province' => 'Savona',
        // Postal code.
        'zip' => '17051',
        // Region used in SEO text and schema.
        'region' => 'Liguria',
        // Country name used in schema/address blocks.
        'country' => 'Italy',
        // Latitude for map pin and schema.org geo data.
        'lat' => 43.95255349558721,
        // Longitude for map pin and schema.org geo data.
        'lng' => 8.153381834769661,
    ],

    // Stable identifier shared by every localized JSON-LD representation.
    'schema' => [
        'identifier' => 'la-caracola-andora',
    ],

    // --- Property specs ---
    'specs' => [
        // Max bed places.
        'beds' => 6,
        // Number of bedrooms.
        'bedrooms' => 2,
        // Number of bathrooms.
        'bathrooms' => 1,
        // Total number of rooms, excluding bathroom and balcony.
        'rooms' => 3,
        // Total apartment square meters.
        'sqm' => 80,
        // Beds described by room for the VacationRental structured data.
        'beds_detail' => [
            ['number' => 1, 'type' => 'Double', 'location' => 'Bedroom'],
            ['number' => 1, 'type' => 'Double', 'location' => 'Bedroom 2'],
            ['number' => 1, 'type' => 'SofaBed', 'location' => 'Living room / kitchen'],
        ],
        // Floor number.
        'floor' => 1,
        // Whether sea view is available.
        'sea_view' => true,
    ],

    // --- Amenities (icon + translation key) ---
    'amenities' => [
        ['icon' => '🌊', 'key' => 'amenity_sea_view'],
        ['icon' => '🌿', 'key' => 'amenity_garden'],
        ['icon' => '🪑', 'key' => 'amenity_balcony'],
        ['icon' => '📶', 'key' => 'amenity_wifi'],
        ['icon' => '📺', 'key' => 'amenity_tv'],
        ['icon' => '🍳', 'key' => 'amenity_kitchen'],
        ['icon' => '🍽️', 'key' => 'amenity_dishwasher'],
        ['icon' => '☕', 'key' => 'amenity_coffee'],
        ['icon' => '🫖', 'key' => 'amenity_kettle'],
        ['icon' => '🥐', 'key' => 'amenity_toaster'],
        ['icon' => '♨️', 'key' => 'amenity_microwave'],
        ['icon' => '🦟', 'key' => 'amenity_mosquito_nets'],
        ['icon' => '🛁', 'key' => 'amenity_bathroom'],
        ['icon' => '🛏️', 'key' => 'amenity_sofa_bed'],
        ['icon' => '🫧', 'key' => 'amenity_washing_machine'],
        ['icon' => '📐', 'key' => 'amenity_surface_80sqm'],
        ['icon' => '🐕', 'key' => 'amenity_pets_allowed'],
        ['icon' => '🅿️', 'key' => 'amenity_private_parking_on_request'],
        ['icon' => '🚭', 'key' => 'amenity_non_smoking_rooms'],
    ],

    // --- Booking defaults (overridden from admin area) ---
    'booking' => [
        // Global minimum nights for public availability request form.
        'min_nights' => 3,
        // Minimum number of days between today and the public check-in date.
        'min_booking_lead_days' => 7,
        // Global maximum nights allowed per booking (linear amortisation model).
        'max_nights' => 28,
        // Fixed cleaning fee (EUR) charged per booking (default pre-filled in admin form).
        'cleaning_fee' => 100,
        // Fixed linen fee (EUR) per guest charged per booking (default pre-filled in admin form).
        'linen_fee_per_person' => 25,
        // Parking fee (EUR) per night charged per booking (default pre-filled in admin form).
        'parking_fee_per_day' => 10,
        // Optional cutoff date (YYYY-MM-DD). If set, prices are hidden from this date onwards.
        // Examples: null (always show), '2027-01-01' (hide prices for stays on/after 2027-01-01).
        'hide_price_from' => '2027-09-01',
        // Informational check-in time shown to users/operations.
        'checkin_time' => '15:00',
        // Informational check-out time shown to users/operations.
        'checkout_time' => '10:00',
    ],

    // --- External calendar synchronization ---
    'calendar' => [
        'export_token' => env('CALENDAR_EXPORT_TOKEN', ''),
        'timezone' => env('CALENDAR_TIMEZONE', 'Europe/Rome'),
        'http_timeout' => (int) env('CALENDAR_HTTP_TIMEOUT', 10),
        'providers' => [
            'airbnb' => 'Airbnb',
            'booking' => 'Booking.com',
            'hometogo' => 'HomeToGo',
            'google_calendar' => 'Google Calendar',
        ],
    ],

    // --- Outbound push to a Google Calendar (its iCal feed is then fed into OTA calendar sync) ---
    'google_calendar_push' => [
        'enabled' => (bool) env('GOOGLE_CALENDAR_PUSH_ENABLED', false),
        'calendar_id' => env('GOOGLE_CALENDAR_ID', ''),
        // Path to the service account JSON key (private, non-web-accessible disk; not committed to the repo).
        'credentials_path' => env('GOOGLE_CALENDAR_CREDENTIALS_PATH', storage_path('app/private/google-calendar-credentials.json')),
    ],

    // --- House rules: parameter values (used in rule text templates) ---
    'rules_values' => [
        // Heating operating hours (in season).
        'heating_start' => '07:00',
        'heating_end' => '22:00',
        // Quiet hours: night range.
        'quiet_night_start' => '23:00',
        'quiet_night_end' => '07:00',
        // Quiet hours: afternoon range.
        'quiet_afternoon_start' => '13:30',
        'quiet_afternoon_end' => '16:00',
        // Check-in security deposit in EUR.
        'checkin_deposit' => '€200',
        // Key loss penalty fee in EUR.
        'key_loss_fee' => '€150',
    ],

    // --- Bank transfer payment instructions (stored on the selected host owner) ---
    'payment' => [
        // Hours the guest has to pay after the confirmation email is sent.
        'deadline_hours' => 48,
        // Days before check-in until which cancellation is free (full refund).
        'free_cancellation_days' => 14,
    ],

    // --- Stripe booking payment policy defaults (overridden by admin settings) ---
    'payment_policy' => [
        'enabled' => false,
        'approved_payment_period_hours' => 48,
        'direct_hold_minutes' => 30,
        'processing_alert_minutes' => 60,
        'free_cancellation_days' => 14,
    ],

    // --- Online check-in (guest self-service document data entry) ---
    'checkin' => [
        // Days before check-in the reminder email is sent if check-in is still incomplete.
        'reminder_lead_days' => env('APARTMENT_CHECKIN_REMINDER_LEAD_DAYS', 7),
    ],

    // Guest review link validity after checkout.
    'review' => [
        'token_expiry_days' => env('APARTMENT_REVIEW_TOKEN_EXPIRY_DAYS', 20),
    ],

    // --- INTERHOME integration ---
    'interhome' => [
        // Official Interhome listing code.
        'code' => 'IT1850.726.1',
        // External Interhome URL for Flow C when used.
        'listing' => env('INTERHOME_LISTING_URL', ''),
    ],

    // --- External booking platforms (for badge/link display) ---
    'platforms' => [
        // Airbnb listing URL (optional).
        'airbnb' => env('AIRBNB_LISTING_URL', ''),
        // Booking.com listing URL (optional).
        'booking' => env('BOOKING_LISTING_URL', ''),
    ],

    // --- Images ---
    // Change these paths when real photos are available.
    // All paths are relative to public/ — use asset() helper in views.
    // Set a path to null to fall back to the placeholder URL defined in the view.
    'images' => [
        // Static hero image for the home page.
        'hero' => 'images/hero-1.jpg',
        // Apartment gallery — add or remove items freely
        'gallery' => [
            'images/apartment/cucina-01-squoosh.jpg',
            'images/apartment/cucina-02-squoosh.jpg',
            'images/apartment/cucina-03-squoosh.jpg',
            'images/apartment/balcone-01-squoosh.jpg',
            'images/apartment/balcone-02-squoosh.jpg',
            'images/apartment/cdl-01-squoosh.jpg',
            'images/apartment/cdl-02-squoosh.jpg',
            'images/apartment/cdl-03-squoosh.jpg',
            'images/apartment/bagno-01-squoosh.jpg',
            'images/apartment/bagno-02-squoosh.jpg',
            'images/apartment/bagno-03-squoosh.jpg',
            'images/apartment/bagno-04-squoosh.jpg',
            'images/apartment/cameretta-01-squoosh.jpg',
            'images/apartment/cameretta-02-squoosh.jpg',
            'images/apartment/cameretta-03-squoosh.jpg',
            'images/apartment/esterno-01-squoosh.jpg',
            'images/apartment/esterno-02-squoosh.jpg',
            'images/apartment/esterno-03-squoosh.jpg',
            'images/apartment/esterno-04-squoosh.jpg',
            'images/apartment/esterno-05-squoosh.jpg',
            'images/apartment/esterno-06-squoosh.jpg',
            'images/apartment/esterno-07-squoosh.jpg',

        ],
        // Open Graph / social sharing image
        'og' => 'images/og-default.png',
    ],

    // --- Home page highlight features (icon + lang key) ---
    'features' => [
        ['icon' => '🌊', 'key' => 'feature_sea'],
        ['icon' => '🌿', 'key' => 'feature_garden'],
        ['icon' => '🪑', 'key' => 'feature_balcony'],
        ['icon' => '🛏️', 'key' => 'feature_beds'],
    ],

    // --- Direct-booking trust signals shown between the hero and the features (icon + lang key) ---
    'trust_badges' => [
        ['icon' => '🏷️', 'key' => 'trust_badge_best_price'],
        ['icon' => '💬', 'key' => 'trust_badge_direct_contact'],
        ['icon' => '📋', 'key' => 'trust_badge_transparent_costs'],
        ['icon' => '🔒', 'key' => 'trust_badge_secure_booking'],
    ],

    // --- Homepage pain-point reassurance (parking, WiFi, distances, heat comfort) — icon + title/text lang keys ---
    'pain_points' => [
        ['icon' => '🅿️', 'title_key' => 'pain_point_parking_title', 'text_key' => 'pain_point_parking_text'],
        ['icon' => '📶', 'title_key' => 'pain_point_wifi_title', 'text_key' => 'pain_point_wifi_text'],
        ['icon' => '📍', 'title_key' => 'pain_point_distances_title', 'text_key' => 'pain_point_distances_text'],
        ['icon' => '🦟', 'title_key' => 'pain_point_comfort_title', 'text_key' => 'pain_point_comfort_text'],
    ],

    // --- House rules (icon + lang keys for title and body text) ---
    'rules' => [
        ['icon' => '🏠', 'title_key' => 'app.rules_respect_title',     'text_key' => 'app.rules_respect_text'],
        ['icon' => '🗑️', 'title_key' => 'app.rules_trash_title',       'text_key' => 'app.rules_trash_text'],
        ['icon' => '🌡️', 'title_key' => 'app.rules_heating_title',     'text_key' => 'app.rules_heating_text'],
        ['icon' => '🌙', 'title_key' => 'app.rules_quiet_title',       'text_key' => 'app.rules_quiet_text'],
        ['icon' => '🚪', 'title_key' => 'app.rules_checkin_title',     'text_key' => 'app.rules_checkin_text'],
        ['icon' => '🔑', 'title_key' => 'app.rules_checkout_title',    'text_key' => 'app.rules_checkout_text'],
        ['icon' => '⚠️', 'title_key' => 'app.rules_keys_title',        'text_key' => 'app.rules_keys_text'],
        ['icon' => '❗', 'title_key' => 'app.rules_warning_title',     'text_key' => 'app.rules_warning_text'],
    ],

    // --- Short-term tourist lease agreement (title + lang keys for title and body text per section) ---
    'terms' => [
        ['title_key' => 'app.terms_s1_title', 'text_key' => 'app.terms_s1_text'],
        ['title_key' => 'app.terms_s2_title', 'text_key' => 'app.terms_s2_text'],
        ['title_key' => 'app.terms_s3_title', 'text_key' => 'app.terms_s3_text'],
        ['title_key' => 'app.terms_s4_title', 'text_key' => 'app.terms_s4_text'],
        ['title_key' => 'app.terms_s5_title', 'text_key' => 'app.terms_s5_text'],
        ['title_key' => 'app.terms_s6_title', 'text_key' => 'app.terms_s6_text'],
    ],

    // --- Useful nearby places (supermarkets / restaurants / health / essentials) ---
    'useful_places' => [
        'supermarkets' => [
            'icon' => '🛒',
            'places' => [
                ['name' => 'Supermercato Crai', 'address' => 'Via Aurelia, 84', 'distance' => '3 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Supermercato+Crai,+Via+Aurelia+84+Andora+Italy', 'note_key' => 'places_crai_note'],
                ['name' => 'Supermercato Conad', 'address' => 'Via Santa Caterina 9', 'distance' => '5 min in auto', 'maps_url' => 'https://www.google.com/maps/search/Conad,+Via+Santa+Caterina+9+Andora+Italy'],
                ['name' => 'Mercato Local', 'address' => 'Via Merula, 10', 'distance' => '5 min in auto', 'maps_url' => 'https://www.google.com/maps/search/Mercato+Local,+Via+Merula+10+Andora+Italy'],
                ['name' => 'Panificio Fabiola', 'address' => 'Via Marco Polo, 25', 'distance' => '15 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Panificio+Fabiola,+Via+Marco+Polo+25+Andora+Italy', 'advice_key' => 'places_panificio_advice'],
            ],
        ],
        'restaurants' => [
            'icon' => '🍽️',
            'places' => [
                ['name' => 'Spaghetteria Salsa', 'address' => 'Via Aurelia, 80', 'distance' => '1 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Spaghetteria+Salsa,+Via+Aurelia+80+Andora+Italy', 'desc_key' => 'places_salsa_desc'],
                ['name' => 'Pizzeria Doppio Zero', 'address' => 'Via dei mille, 68', 'distance' => '15 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Pizzeria+Doppio+Zero,+Via+dei+mille+68+Andora+Italy', 'desc_key' => 'places_pizza_desc'],
                ['name' => 'Single fin', 'address' => 'Via Sant\'Ambrogio, 1', 'distance' => '3 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Single+fin,+Via+Sant+Ambrogio+1+Andora+Italy'],
                ['name' => 'Cento90', 'address' => 'Via Roma, 33', 'distance' => '10 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Cento90,+Via+Roma+33+Andora+Italy', 'desc_key' => 'places_cento90_desc'],
                ['name' => 'Gelateria L\'era Glaciale', 'address' => 'Via Aurelia 174', 'distance' => '15 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Gelateria+L\'era+Glaciale,+Via+Aurelia+174+Andora+Italy', 'note_key' => 'places_gelato_note'],
            ],
        ],
        'health' => [
            'icon' => '💊',
            'places' => [
                ['name' => 'Farmacia Borgarello', 'address' => 'Via Clavesana, 51', 'distance' => '15 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Farmacia+Borgarello,+Via+Clavesana+51+Andora+Italy'],
                ['name' => 'Guardia Medica', 'address' => 'Servizio Medico Turistico', 'maps_url' => 'tel:+39-800-556-688', 'desc_key' => 'places_guardia_medica_desc'],
                ['name' => 'Emergenze', 'address' => 'Numero Unico Europeo', 'maps_url' => 'tel:112', 'desc_key' => 'places_emergencies_desc'],
            ],
        ],
        'essentials' => [
            'icon' => '🏦',
            'places' => [
                ['name' => 'Bancomat', 'address' => 'Via Doria, 33', 'distance' => '15 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/ATM,+Via+Doria+33+Andora+Italy'],
                ['name' => 'Ufficio Postale', 'address' => 'Via Aurelia, 132', 'distance' => '10 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Ufficio+Postale,+Via+Aurelia+132+Andora+Italy'],
                ['name' => 'Stazione Ferroviaria', 'address' => 'Via Santa Caterina, 6', 'distance' => '25 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Stazione+Ferroviaria,+Via+Santa+Caterina+6+Andora+Italy'],
                ['name' => 'Cartolibreria Punto&Virgola', 'address' => 'Via Clavesana, 69', 'distance' => '15 min a piedi', 'maps_url' => 'https://www.google.com/maps/search/Cartolibreria+Punto+e+Virgola,+Via+Clavesana+69+Andora+Italy'],
            ],
        ],
    ],

    // --- SEO defaults per locale (override in lang files for more control) ---
    'seo' => [
        'it' => [
            'title' => 'La Caracola | Appartamento Vacanza ad Andora — Riviera dei Fiori, Liguria',
            'description' => 'Affitta La Caracola ad Andora, nella Riviera dei Fiori (Liguria). Appartamento sul mare: 2 camere, 6 posti letto, balcone con vista mare e giardino, a pochi passi dalla spiaggia. Soggiorno minimo 3 notti.',
        ],
        'en' => [
            'title' => 'La Caracola | Self-Catering Holiday Apartment in Andora, Italian Riviera',
            'description' => 'Rent La Caracola, a self-catering holiday apartment in Andora on the Italian Riviera (Liguria): 2 bedrooms, sleeps 6, sea-view balcony and garden, steps from the beach. Minimum stay 3 nights.',
        ],
        'fr' => [
            'title' => 'La Caracola | Appartement de Vacances à Andora — Riviera Italienne',
            'description' => 'Louez La Caracola, appartement de vacances à Andora sur la Riviera italienne (Ligurie) : 2 chambres, 6 personnes, balcon vue mer et jardin, à deux pas de la plage. Séjour minimum 3 nuits.',
        ],
        'de' => [
            'title' => 'La Caracola | Ferienwohnung in Andora, Ligurien — Direkt am Meer',
            'description' => 'Ferienwohnung La Caracola in Andora, an der Blumenriviera (Ligurien): 2 Schlafzimmer, 6 Schlafplätze, Balkon mit Meerblick und Garten, nur wenige Schritte zum Strand. Mindestaufenthalt 3 Nächte.',
        ],
    ],

];
