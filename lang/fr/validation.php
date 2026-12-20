<?php

// Messages de validation en français (règles utilisées par l'application).
return [
    'accepted' => 'Le champ :attribute doit être accepté.',
    'array' => 'Le champ :attribute doit être une liste.',
    'before_or_equal' => 'Le champ :attribute doit être une date antérieure ou égale à aujourd’hui.',
    'boolean' => 'Le champ :attribute doit être vrai ou faux.',
    'date' => 'Le champ :attribute n’est pas une date valide.',
    'exists' => 'La valeur choisie pour :attribute est inconnue.',
    'file' => 'Le champ :attribute doit être un fichier.',
    'in' => 'La valeur choisie pour :attribute est invalide.',
    'integer' => 'Le champ :attribute doit être un nombre entier.',
    'max' => [
        'array' => 'Le champ :attribute ne peut pas contenir plus de :max éléments.',
        'file' => 'Le fichier :attribute ne peut pas dépasser :max kilo-octets.',
        'multiple_of' => 'Le champ :attribute doit être un multiple de :value.',
        'numeric' => 'Le champ :attribute ne peut pas dépasser :max.',
        'string' => 'Le champ :attribute ne peut pas dépasser :max caractères.',
    ],
    'min' => [
        'array' => 'Le champ :attribute doit contenir au moins :min élément(s).',
        'file' => 'Le fichier :attribute doit faire au moins :min kilo-octets.',
        'multiple_of' => 'Le champ :attribute doit être un multiple de :value.',
        'numeric' => 'Le champ :attribute doit être au moins :min.',
        'string' => 'Le champ :attribute doit contenir au moins :min caractères.',
    ],
    'multiple_of' => 'Le champ :attribute doit être un multiple de :value.',
    'numeric' => 'Le champ :attribute doit être un nombre.',
    'regex' => 'Le format du champ :attribute est invalide.',
    'required' => 'Le champ :attribute est obligatoire.',
    'required_if' => 'Le champ :attribute est obligatoire.',
    'required_with' => 'Le champ :attribute est obligatoire.',
    'string' => 'Le champ :attribute doit être un texte.',
    'unique' => 'Cette valeur de :attribute est déjà utilisée.',
    'url' => 'Le champ :attribute doit être une adresse web (http ou https).',
    'uuid' => 'Le champ :attribute doit être un identifiant valide.',

    'attributes' => [
        'name' => 'nom', 'category' => 'catégorie', 'subcategory' => 'sous-catégorie', 'brand' => 'marque',
        'abv' => 'degré', 'volume_ml' => 'contenance', 'age_years' => 'âge', 'vintage' => 'millésime',
        'bottled_year' => 'année de mise en bouteille', 'country_code' => 'code pays', 'rated_on' => 'date',
        'score_100' => 'note sur 100', 'value_for_money_10' => 'qualité-prix', 'price_chf' => 'prix',
        'acquired_on' => 'date d’achat', 'supplier' => 'fournisseur', 'label' => 'nom', 'term' => 'synonyme',
        'photo' => 'photo', 'password' => 'mot de passe', 'code' => 'code',
    ],
];
