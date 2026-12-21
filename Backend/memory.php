<?php
// Mémoire conversationnelle durable, résumés incrémentaux et résolution des questions de suivi pour Sekou

function sekou_clean_message_for_context(string $content, int $maxLen = 6000): string {
    $cleaned = preg_replace_callback(
        '/\[\[SEKOU_RENDERED_IMAGE:([^|\]]+)\|([^|\]]*)\|([^\]]+)\]\]/u',
        fn($m) => '[Image générée précédemment' . (trim($m[2]) !== '' ? ' : ' . trim($m[2]) : '') . ']',
        $content
    ) ?? $content;

    $cleaned = preg_replace_callback(
        '/\[\[SEKOU_CHART\]\]([\s\S]*?)\[\[\/SEKOU_CHART\]\]/u',
        function ($m) {
            $spec = json_decode(trim($m[1]), true);
            $title = is_array($spec) ? trim((string) ($spec['title'] ?? '')) : '';
            return '[Graphique statistique affiché précédemment' . ($title !== '' ? ' : ' . $title : '') . ']';
        },
        $cleaned
    ) ?? $cleaned;

    $cleaned = preg_replace_callback(
        '/\[\[SEKOU_GRAPH\]\]([\s\S]*?)\[\[\/SEKOU_GRAPH\]\]/u',
        function ($m) {
            $spec = json_decode(trim($m[1]), true);
            $title = is_array($spec) ? trim((string) ($spec['title'] ?? '')) : '';
            return '[Courbe mathématique affichée précédemment' . ($title !== '' ? ' : ' . $title : '') . ']';
        },
        $cleaned
    ) ?? $cleaned;

    $cleaned = trim($cleaned);
    if (mb_strlen($cleaned) > $maxLen) {
        $head = mb_substr($cleaned, 0, (int) ($maxLen * 0.72));
        $tail = mb_substr($cleaned, -((int) ($maxLen * 0.22)));
        $cleaned = $head . "\n… [extrait intermédiaire abrégé] …\n" . $tail;
    }
    return $cleaned;
}

function sekou_strip_code_blocks(string $text): string {
    $noFence = preg_replace('/```[\s\S]*?```/u', ' ', $text) ?? $text;
    $noWidgets = preg_replace('/\[\[SEKOU_[A-Z_]+[\s\S]*?\[\[\/SEKOU_[A-Z_]+\]\]/u', ' ', $noFence) ?? $noFence;
    $noInlineWidgets = preg_replace('/\[\[SEKOU_[^\]]+\]\]/u', ' ', $noWidgets) ?? $noWidgets;
    return trim($noInlineWidgets);
}

function sekou_clean_option_label(string $raw): string {
    $s = trim($raw, " \t\n\r\0\x0B?!.,;:\"'«»");
    if (substr_count($s, '(') !== substr_count($s, ')')) {
        $s = trim($s, '()');
    }
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    // Retire un pronom/intro verbeux au début si présent
    $s = preg_replace('/^(?:que\s+(?:je|nous|tu|l\'on)\s+(?:t\'|te\s+|vous\s+)?(?:explique|d[eé]taille|d[eé]taillions|fasse|fassions|montre|voit|voyions|passions\s+[àa]|abordions)\s+|de\s+(?:voir|faire|d[eé]tailler)\s+|plut[oô]t\s+)/iu', '', $s) ?? $s;
    return trim(mb_substr($s, 0, 180));
}

function sekou_is_trivial_followup_text(string $msg): bool {
    $norm = mb_strtolower(trim($msg));
    $norm = preg_replace('/[?!.,;:\s]+$/u', '', $norm) ?? $norm;
    if ($norm === '' || mb_strlen($norm) <= 3) {
        return true;
    }
    $exactTrivial = [
        'oui', 'ouais', 'non', 'ok', 'okay', 'd\'accord', 'daccord', 'bien sur', 'bien sûr',
        'continue', 'continue stp', 'vas-y', 'vas y', 'go', 'developpe', 'développe',
        'approfondis', 'explique', 'explique-moi', 'explique moi', 'pourquoi', 'comment',
        'comment ca', 'comment ça', 'et ensuite', 'la suite', 'donne un exemple',
        'donne-moi un exemple', 'un exemple', 'fais plus simple', 'plus simple',
        'explique plus simplement', 'je n\'ai pas compris', 'j\'ai pas compris', 'pas compris',
        'reprends depuis le debut', 'reprends depuis le début', 'le premier', 'la premiere',
        'la première', 'le deuxieme', 'le deuxième', 'la deuxieme', 'la deuxième',
        'le second', 'la seconde', 'les deux', 'tous les deux', 'donne-moi un exercice',
        'donne un exercice', 'un exercice', 'merci', 'c\'est bon', 'exact',
    ];
    return in_array($norm, $exactTrivial, true);
}

function sekou_derive_topic_label(string $userMsg, string $assistantReply = ''): string {
    $cleanUser = trim(preg_replace('/^📎\s*\[[^\]]+\]\s*/u', '', $userMsg) ?? $userMsg);
    $cleanUser = preg_replace('/\s+/u', ' ', $cleanUser) ?? $cleanUser;

    if ($cleanUser !== '' && !sekou_is_trivial_followup_text($cleanUser) && mb_strlen($cleanUser) >= 4) {
        $topic = preg_replace(
            '/^(?:bonjour|salut|sekou|stp|s\'il te pla[iî]t|peux-tu|pourrais-tu|tu peux|veux-tu|explique-moi|explique moi|parle-moi de|donne-moi|c\'est quoi|qu\'est-ce que|qu\'est ce que)\s+/iu',
            '',
            $cleanUser
        ) ?? $cleanUser;
        $topic = preg_replace('/^(?:bri[eè]vement|rapidement|simplement|en\s+d[eé]tail)\s+/iu', '', $topic) ?? $topic;
        $topic = trim($topic, " \t\n\r\0\x0B?!.,;:");
        if (mb_strlen($topic) >= 4) {
            return mb_substr($topic, 0, 220);
        }
    }

    $plainReply = sekou_strip_code_blocks($assistantReply);
    if (preg_match('/^#{1,3}\s+(.+)$/mu', $plainReply, $hm)) {
        return mb_substr(trim($hm[1]), 0, 220);
    }
    if (preg_match('/^([^\n.!?]{8,140})/u', $plainReply, $sm)) {
        return mb_substr(trim($sm[1]), 0, 220);
    }
    return '';
}

function sekou_extract_assistant_state(string $assistantReply, string $userMsg = '', array $prevState = []): array {
    $plain = sekou_strip_code_blocks($assistantReply);
    $plainNoBold = str_replace(['**', '__', '`'], '', $plain);

    $pendingQuestion = '';
    $pendingOptions  = [];

    // Récupère les derniers paragraphes non vides (là où se trouvent les questions / propositions de suivi)
    $paras = preg_split("/\n{2,}/u", $plainNoBold, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $tailText = implode("\n", array_slice($paras, -3));
    $lines = array_values(array_filter(array_map('trim', explode("\n", $tailText)), fn($l) => $l !== ''));

    // Cherche la dernière phrase interrogative
    $flatTail = implode(' ', $lines);
    if (preg_match_all('/([^.!?\n]*\?)/u', $flatTail, $qm) && !empty($qm[1])) {
        $lastQ = trim(end($qm[1]));
        if (mb_strlen($lastQ) >= 8) {
            $pendingQuestion = mb_substr($lastQ, 0, 450);
        }
    }

    // Extraction des options si une question a été posée
    if ($pendingQuestion !== '') {
        // Cas 1 : Question binaire / multi-choix ("Veux-tu A ou préfères-tu B ?", "A, B ou C ?")
        if (preg_match('/(?:veux-tu|souhaites-tu|pr[eé]f[eè]res-tu|tu pr[eé]f[eè]res|voudrais-tu|dois-je|on passe|commencer par)\s+(.+?)\s*,?\s+ou\s+(?:pr[eé]f[eè]res-tu|veux-tu|souhaites-tu|bien|plut[oô]t)?\s*(.+?)\s*\?$/iu', $pendingQuestion, $bm)) {
            $leftRaw  = trim($bm[1]);
            $rightRaw = trim($bm[2]);
            // Ne découpe pas sur une virgule d'apposition ("... , comme ...", "... , par exemple ...")
            $hasApposition = preg_match('/,\s*(?:comme|par\s+exemple|notamment|c\'est-[àa]-dire|soit|qui|dont)\b/iu', $leftRaw) === 1;
            $leftParts = (!$hasApposition && mb_strlen($leftRaw) < 150)
                ? (preg_split('/\s*,\s*(?=[a-zàâäéèêëîïôöùûüç0-9])/iu', $leftRaw) ?: [$leftRaw])
                : [$leftRaw];
            if (count($leftParts) >= 2 && count($leftParts) <= 3) {
                foreach ($leftParts as $lp) {
                    $c = sekou_clean_option_label($lp);
                    if ($c !== '') {
                        $pendingOptions[] = $c;
                    }
                }
            } else {
                $c1 = sekou_clean_option_label($leftRaw);
                if ($c1 !== '') {
                    $pendingOptions[] = $c1;
                }
            }
            $c2 = sekou_clean_option_label($rightRaw);
            if ($c2 !== '') {
                $pendingOptions[] = $c2;
            }
        } elseif (preg_match('/\b(?:lequel|laquelle|lesquels|quel(?:le)?\s+(?:option|choix|sujet|point|aspect|exemple|m[eé]thode)|parmi|l\'un\s+d\'eux|choisis|pr[eé]f[eè]res)\b/iu', $pendingQuestion)) {
            // Cas 2 : Liste numérotée / à puces uniquement quand la question demande explicitement de choisir parmi ces items
            $listOpts = [];
            foreach ($lines as $l) {
                if (preg_match('/^(?:\d+[.)]|[-*•])\s+(.+)$/u', $l, $lm)) {
                    $opt = trim($lm[1], " \t\n\r\0\x0B.;:");
                    if ($opt !== '' && mb_strlen($opt) <= 180) {
                        $listOpts[] = $opt;
                    }
                }
            }
            if (count($listOpts) >= 2 && count($listOpts) <= 5) {
                $pendingOptions = $listOpts;
            }
        } elseif (preg_match('/^(.{4,90}?)\s+ou\s+(?:plut[oô]t\s+)?(.{4,90}?)\s*\?$/iu', $pendingQuestion, $gm)) {
            $left = sekou_clean_option_label($gm[1]);
            $right = sekou_clean_option_label($gm[2]);
            if ($left !== '' && $right !== '' && mb_strtolower($left) !== mb_strtolower($right)) {
                $pendingOptions = [$left, $right];
            }
        }
    }

    $pendingOptions = array_values(array_unique(array_filter($pendingOptions, fn($o) => $o !== '')));

    $prevTopic = trim((string) ($prevState['active_topic'] ?? ''));
    $newTopic  = sekou_derive_topic_label($userMsg, $assistantReply);
    $activeTopic = (!sekou_is_trivial_followup_text($userMsg) && $newTopic !== '')
        ? $newTopic
        : ($prevTopic !== '' ? $prevTopic : $newTopic);

    $keyFacts = is_array($prevState['key_facts'] ?? null) ? $prevState['key_facts'] : [];
    $keyFacts = sekou_extract_key_facts($userMsg, $keyFacts);

    return [
        'active_topic'     => mb_substr($activeTopic, 0, 250),
        'pending_question' => $pendingQuestion,
        'pending_options'  => array_slice($pendingOptions, 0, 5),
        'key_facts'        => array_slice($keyFacts, -10),
    ];
}

function sekou_extract_key_facts(string $userMsg, array $existingFacts = []): array {
    $facts = array_values(array_filter(array_map('strval', $existingFacts), fn($f) => trim($f) !== ''));
    $patterns = [
        '/\b(?:je travaille|j\'utilise|on utilise|mon projet(?:\s+est)?|nous utilisons)\s+(?:sur|avec|en|le|la|l\')?\s*([^.!?\n]{3,70})/iu',
        '/\b(?:je suis en|je pr[eé]pare)\s+([^.!?\n]{3,60})/iu',
        '/\bmon langage (?:pr[eé]f[eé]r[eé]|principal)\s+est\s+([^.!?\n]{1,40})/iu',
    ];
    foreach ($patterns as $pat) {
        if (preg_match($pat, $userMsg, $m)) {
            $fact = trim(preg_replace('/\s+/u', ' ', $m[0]) ?? $m[0]);
            $fact = mb_substr($fact, 0, 120);
            if ($fact !== '' && !in_array($fact, $facts, true)) {
                $facts[] = $fact;
            }
        }
    }
    return array_slice($facts, -10);
}

function sekou_has_rag_document_intent(string $message): bool {
    return preg_match(
        '/\b(cours|document|documents|support|supports|pdf|polycop|poly|diapo|diapositive|slide|syllabus|r[eè]glement|scolarit[eé]|esp|dakar|rattrapage|absence|absences|moyenne|cr[eé]dit|cr[eé]dits|examen|examens|partiel|tp|td|horaire|horaires|emploi du temps|biblioth[eè]que|base documentaire|programme|coefficient|prof|professeur|departement|d[eé]partement|note [eé]liminatoire|d[eé]l[eé]gu[eé]|passage|redoublement|comptable|sonatel|rapport)\b/iu',
        $message
    ) === 1;
}

function sekou_analyze_turn(string $message, array $history, array $convState = []): array {
    $raw = trim($message);
    $norm = mb_strtolower($raw);
    $norm = preg_replace('/\s+/u', ' ', $norm) ?? $norm;
    $normClean = trim(preg_replace('/[?!.,;:\s]+$/u', '', $norm) ?? $norm);

    $lastAssistantMsg = '';
    $lastUserMsg = '';
    for ($i = count($history) - 1; $i >= 0; $i--) {
        if ($lastAssistantMsg === '' && ($history[$i]['role'] ?? '') === 'assistant') {
            $lastAssistantMsg = (string) ($history[$i]['content'] ?? '');
        } elseif ($lastUserMsg === '' && ($history[$i]['role'] ?? '') === 'user') {
            $lastUserMsg = (string) ($history[$i]['content'] ?? '');
        }
        if ($lastAssistantMsg !== '' && $lastUserMsg !== '') {
            break;
        }
    }

    // Reconstitution automatique de l'état si la conversation date d'avant la migration
    $activeTopic     = trim((string) ($convState['active_topic'] ?? ''));
    $pendingQuestion = trim((string) ($convState['pending_question'] ?? ''));
    $pendingOptions  = is_array($convState['pending_options'] ?? null) ? $convState['pending_options'] : [];

    if ($lastAssistantMsg !== '' && ($pendingQuestion === '' && $activeTopic === '')) {
        $derived = sekou_extract_assistant_state($lastAssistantMsg, $lastUserMsg, $convState);
        $activeTopic     = $derived['active_topic'];
        $pendingQuestion = $derived['pending_question'];
        $pendingOptions  = $derived['pending_options'];
    } elseif ($activeTopic === '' && $lastUserMsg !== '') {
        $activeTopic = sekou_derive_topic_label($lastUserMsg, $lastAssistantMsg);
    }

    $hasHistory   = !empty($history);
    $wantsDocRag  = sekou_has_rag_document_intent($raw);
    $explicitShift = preg_match('/\b(changeons de sujet|autre question|nouvelle question|nouveau sujet|rien [aà] voir|sujet diff[eé]rent)\b/iu', $raw) === 1;

    $result = [
        'turn_type'           => 'new_question',
        'is_followup'         => false,
        'needs_clarification' => false,
        'resolved_choice'     => '',
        'resolved_query'      => $raw,
        'active_topic'        => $activeTopic,
        'pending_question'    => $pendingQuestion,
        'pending_options'     => $pendingOptions,
        'rag_policy'          => 'search',
        'rag_query'           => $raw,
        'prompt_directive'    => '',
    ];

    if (!$hasHistory || $explicitShift) {
        $result['turn_type'] = $explicitShift ? 'topic_shift' : 'new_question';
        return $result;
    }

    // 1. Réponse affirmative courte ou combinée ("Oui", "OUI", "Oui, explique-moi", "D'accord, continue")
    $isAffirmation = preg_match(
        '/^(?:oui|ouais|ok|okay|d\'?accord|bien\s+s[uû]r|volontiers|avec\s+plaisir|vas-?y|go|[cç]a\s+marche|exact|c\'est\s+[cç]a|carr[eé]ment|tout\s+[aà]\s+fait|affirmatif|je\s+veux\s+bien)(?:[\s,]+(?:stp|s\'il\s+te\s+pla[iî]t|merci|vas-?y|continue|explique(?:-moi)?|d[eé]veloppe|fais-?le|lance-?toi|je\s+veux\s+bien(?:\s+que\s+tu\s+continues)?)){0,3}$/iu',
        $normClean
    ) === 1;

    if ($isAffirmation) {
        $result['turn_type']   = 'affirmation';
        $result['is_followup'] = true;
        $result['rag_policy']  = 'skip';

        if (count($pendingOptions) >= 2) {
            $result['needs_clarification'] = true;
            $optLines = [];
            foreach ($pendingOptions as $idx => $opt) {
                $optLines[] = ($idx + 1) . ') ' . $opt;
            }
            $result['resolved_query'] = 'Clarifier le choix entre : ' . implode(' OU ', $pendingOptions);
            $result['prompt_directive'] = "<followup_resolution>\n"
                . "ANALYSE DU SUIVI : L'étudiant vient de répondre « {$raw} » à ta dernière question qui contenait PLUSIEURS options distinctes :\n"
                . "Question posée : {$pendingQuestion}\n"
                . "Options proposées :\n- " . implode("\n- ", $optLines) . "\n"
                . "RÈGLE IMPÉRATIVE : L'intention est ambiguë car il y a plusieurs choix. N'abandonne JAMAIS ce sujet et ne réponds pas avec un autre thème.\n"
                . "Demande-lui poliment et brièvement laquelle de ces options il préfère (ou s'il souhaite les deux), en citant clairement les options ci-dessus.\n"
                . "</followup_resolution>";
        } elseif ($pendingQuestion !== '' || !empty($pendingOptions)) {
            $target = $pendingOptions[0] ?? $pendingQuestion;
            $result['resolved_choice'] = $target;
            $result['resolved_query']  = trim($activeTopic . ' — ' . $target);
            $result['prompt_directive'] = "<followup_resolution>\n"
                . "ANALYSE DU SUIVI : L'étudiant répond « {$raw} » à ta proposition unique précédente (« {$pendingQuestion} »).\n"
                . "Sujet actif : " . ($activeTopic !== '' ? $activeTopic : $target) . "\n"
                . "RÈGLE IMPÉRATIVE : Son intention est claire. Ne redemande PAS confirmation : commence immédiatement et directement ce que tu as proposé.\n"
                . "</followup_resolution>";
        } else {
            $result['turn_type'] = 'continuation';
            $result['resolved_query'] = trim($activeTopic . ' — poursuivre');
            $result['prompt_directive'] = "<followup_resolution>\n"
                . "ANALYSE DU SUIVI : L'étudiant acquiesce (« {$raw} ») pour poursuivre l'échange en cours.\n"
                . "Sujet actif : {$activeTopic}\n"
                . "Poursuis naturellement sur ce sujet.\n"
                . "</followup_resolution>";
        }
        return $result;
    }

    // 2. Réponse négative courte ("Non", "Non merci", "Pas besoin", "Ni l'un ni l'autre")
    $isNegation = preg_match(
        '/^(?:non|non\s+merci|pas\s+besoin|pas\s+maintenant|laisse\s+tomber|c\'est\s+bon|aucun|ni\s+l\'un\s+ni\s+l\'autre)$/iu',
        $normClean
    ) === 1;
    if ($isNegation) {
        $result['turn_type']   = 'negation';
        $result['is_followup'] = true;
        $result['rag_policy']  = 'skip';
        $result['resolved_query'] = "Refus de la proposition précédente concernant : {$activeTopic}";
        $result['prompt_directive'] = "<followup_resolution>\n"
            . "ANALYSE DU SUIVI : L'étudiant répond « {$raw} » à ta dernière proposition (« {$pendingQuestion} »).\n"
            . "Prends acte brièvement sans insister et demande-lui ce qu'il souhaite aborder ensuite" . ($activeTopic !== '' ? " à propos de « {$activeTopic} » ou d'un autre sujet" : '') . ".\n"
            . "</followup_resolution>";
        return $result;
    }

    // 3. Sélection d'option ("Le premier", "Explique le deuxième", "Les deux", "Option 2", "2", ou reprise d'une option)
    $selectedIndex = null;
    $selectBoth = false;
    $optProbe = trim(preg_replace('/^(?:explique(?:-moi)?|d[eé]taille(?:-moi)?|choisis|prends|fais|donne(?:-moi)?|montre(?:-moi)?|plut[oô]t|je\s+(?:veux|pr[eé]f[eè]re|choisis))\s+/iu', '', $normClean) ?? $normClean);
    $optProbe = trim(preg_replace('/\s+(?:stp|s\'il\s+te\s+pla[iî]t|merci)$/iu', '', $optProbe) ?? $optProbe);
    if (preg_match('/^(?:les\s+deux|tous\s+les\s+deux|les\s+2|toutes\s+les\s+options|l\'un\s+et\s+l\'autre)$/iu', $optProbe)) {
        $selectBoth = true;
    } elseif (preg_match('/^(?:le\s+premier|la\s+premi[eè]re|premier|premi[eè]re|option\s*1|choix\s*1|le\s*1|1)$/iu', $optProbe)) {
        $selectedIndex = 0;
    } elseif (preg_match('/^(?:le\s+deuxi[eè]me|la\s+deuxi[eè]me|le\s+second|la\s+seconde|deuxi[eè]me|second|seconde|option\s*2|choix\s*2|le\s*2|2)$/iu', $optProbe)) {
        $selectedIndex = 1;
    } elseif (preg_match('/^(?:le\s+troisi[eè]me|la\s+troisi[eè]me|troisi[eè]me|option\s*3|choix\s*3|le\s*3|3)$/iu', $optProbe)) {
        $selectedIndex = 2;
    } elseif (count($pendingOptions) >= 2 && mb_strlen($normClean) <= 60) {
        // Match direct par mots-clés contre les options proposées (ex: "les clés SSH", "en Java")
        $msgTokens = array_filter(
            preg_split('/[^\p{L}\p{N}_]+/u', $normClean, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn($w) => mb_strlen($w) >= 2 && !in_array($w, ['le', 'la', 'les', 'de', 'du', 'des', 'en', 'un', 'une', 'et', 'ou', 'pour', 'sur'], true)
        );
        if (!empty($msgTokens)) {
            $bestIdx = null;
            $bestHits = 0;
            foreach ($pendingOptions as $idx => $opt) {
                $optLower = mb_strtolower($opt);
                $hits = 0;
                foreach ($msgTokens as $tk) {
                    if (mb_strpos($optLower, $tk) !== false) {
                        $hits++;
                    }
                }
                if ($hits > $bestHits) {
                    $bestHits = $hits;
                    $bestIdx = $idx;
                }
            }
            if ($bestIdx !== null && $bestHits >= 1) {
                $selectedIndex = $bestIdx;
            }
        }
    }

    if ($selectBoth || $selectedIndex !== null) {
        $result['turn_type']   = 'ordinal_choice';
        $result['is_followup'] = true;
        $result['rag_policy']  = $wantsDocRag ? 'contextual_search' : 'skip';

        if ($selectBoth) {
            $desc = !empty($pendingOptions) ? implode(' ET ', $pendingOptions) : $pendingQuestion;
            $result['resolved_choice'] = 'both';
            $result['resolved_query']  = trim($activeTopic . ' — les deux options : ' . $desc);
            $result['prompt_directive'] = "<followup_resolution>\n"
                . "ANALYSE DU SUIVI : L'étudiant choisit LES DEUX options proposées dans ta question (« {$pendingQuestion} »).\n"
                . (!empty($pendingOptions) ? "Options à traiter dans l'ordre : " . implode(' ; ', $pendingOptions) . "\n" : '')
                . "Traite clairement et complètement les deux choix dans ta réponse.\n"
                . "</followup_resolution>";
        } else {
            $chosen = $pendingOptions[$selectedIndex] ?? ('Option #' . ($selectedIndex + 1));
            $result['resolved_choice'] = $chosen;
            $result['resolved_query']  = trim($activeTopic . ' — ' . $chosen);
            $result['rag_query']       = $result['resolved_query'];
            $result['prompt_directive'] = "<followup_resolution>\n"
                . "ANALYSE DU SUIVI : L'étudiant a sélectionné l'option #" . ($selectedIndex + 1) . " suite à ta question (« {$pendingQuestion} ») :\n"
                . "Choix retenu : {$chosen}\n"
                . ($activeTopic !== '' ? "Sujet actif : {$activeTopic}\n" : '')
                . "Réponds directement et précisément sur ce choix sans demander de nouvelle confirmation.\n"
                . "</followup_resolution>";
        }
        return $result;
    }

    // 4. Continuation / Approfondissement / Exemple / Simplification / Clarification
    $turnKind = null;
    if (preg_match('/^(?:continue|continuez|continue\s+stp|vas-?y\s+continue|la\s+suite|ensuite|et\s+ensuite|et\s+apr[eè]s|poursuis)\b/iu', $normClean)) {
        $turnKind = 'continuation';
    } elseif (preg_match('/^(?:fais\s+plus\s+simple|plus\s+simple|explique\s+plus\s+simplement|simplifie|je\s+n\'?ai\s+pas\s+compris|j\'ai\s+pas\s+compris|pas\s+compris|reprends\s+depuis\s+le\s+d[eé]but|recommence|r[eé]sume)\b/iu', $normClean)) {
        $turnKind = 'simplification';
    } elseif (preg_match('/^(?:donne(?:-moi)?\s+(?:un|des|d\'autres)\s+exemples?|un\s+(?:autre\s+)?exemple|exemple\s+pratique|donne(?:-moi)?\s+(?:un|des)\s+exercices?|un\s+exercice|d[eé]veloppe|approfondis|d[eé]taille|explique(?:-moi)?|pourquoi|comment\s+[cç]a|comment\s+faire)\b/iu', $normClean)) {
        $turnKind = 'elaboration';
    } else {
        // Détection contextuelle structurelle : phrase courte avec anaphore ou conjonction de suite ("Et malloc ?", "Pourquoi ?", "Avec un tableau ?")
        $wordCount = count(preg_split('/\s+/u', $normClean, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $startsWithConjunction = preg_match('/^(?:et|mais|donc|du\s+coup|sinon|pourtant|alors|concernant|pour|avec|sans|et\s+pour|et\s+si|et\s+avec|et\s+en)\b/iu', $normClean) === 1;
        $hasAnaphora = preg_match('/\b([cç]a|cela|ceci|celui-ci|celle-ci|ceux-ci|celles-ci|ce\s+point|cette\s+notion|cette\s+m[eé]thode|ce\s+code|cet\s+exemple|cette\s+fonction|ce\s+cas|le\s+m[eê]me|la\s+m[eê]me|tir[eé]\s+de\s+mon\s+cours|mon\s+cours)\b/iu', $normClean) === 1;

        if ($hasAnaphora || ($startsWithConjunction && $wordCount <= 8 && !$wantsDocRag) || ($wordCount <= 4 && !$wantsDocRag)) {
            $turnKind = 'contextual_followup';
        }
    }

    if ($turnKind !== null) {
        $result['turn_type']   = $turnKind;
        $result['is_followup'] = true;

        $baseTopic = $activeTopic !== '' ? $activeTopic : sekou_derive_topic_label($lastUserMsg, $lastAssistantMsg);
        $result['resolved_query'] = $baseTopic !== '' ? "{$raw} (dans le contexte de : {$baseTopic})" : $raw;

        if ($wantsDocRag) {
            // Situation C : suivi nécessitant le RAG (ex: "Donne-moi un exemple tiré de mon cours")
            $result['rag_policy'] = 'contextual_search';
            $result['rag_query']  = trim($baseTopic . ' ' . $raw);
        } else {
            // Situation B : suivi purement conversationnel -> ne pas polluer avec des docs RAG hors sujet
            $result['rag_policy'] = 'skip';
        }

        $result['prompt_directive'] = "<followup_resolution>\n"
            . "ANALYSE DU SUIVI ({$turnKind}) : Le message « {$raw} » s'inscrit dans la continuité directe de l'échange précédent.\n"
            . ($baseTopic !== '' ? "Sujet actif en cours : {$baseTopic}\n" : '')
            . ($pendingQuestion !== '' ? "Dernière question posée par Sekou : {$pendingQuestion}\n" : '')
            . "RÈGLE : Réponds en tenant compte du sujet actif et des messages précédents de cette conversation, sans changer de thème.\n"
            . "</followup_resolution>";
        return $result;
    }

    // Situation A : nouvelle question potentiellement documentaire (ou changement explicite de sous-sujet autonome)
    $result['turn_type']   = 'new_question';
    $result['is_followup'] = false;
    $result['rag_policy']  = 'search';
    $result['rag_query']   = $raw;
    return $result;
}

function sekou_summarize_older_messages(
    array $olderMessages,
    string $existingSummary,
    array $config,
    bool $allowLlm = true,
    int $uid = 0
): string {
    if (empty($olderMessages)) {
        return trim($existingSummary);
    }

    $transcript = [];
    foreach ($olderMessages as $m) {
        $who = ($m['role'] ?? 'user') === 'assistant' ? 'Sekou' : 'Étudiant';
        $txt = sekou_clean_message_for_context((string) ($m['content'] ?? ''), 900);
        if ($txt !== '') {
            $transcript[] = "{$who} : {$txt}";
        }
    }
    $joined = implode("\n", $transcript);

    if ($allowLlm && !empty($config['api_key']) && function_exists('sekou_ask_gemini')) {
        $prompt = "Mets à jour le résumé mémoire concis de cette conversation pédagogique entre un étudiant (ESP Dakar Génie Informatique) et Sekou.\n"
            . "Objectif : conserver uniquement les sujets abordés, notions déjà expliquées, préférences techniques (langage, OS, niveau), exercices en cours et décisions prises.\n"
            . "Maximum 1200 caractères, sous forme de puces courtes en français. N'invente rien.\n\n"
            . ($existingSummary !== '' ? "Résumé précédent :\n{$existingSummary}\n\n" : '')
            . "Nouveaux échanges à intégrer :\n{$joined}";

        $payload = [
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
        ];
        $models = array_values(array_unique(array_filter([
            $config['fallback_model'] ?? null,
            $config['model'] ?? 'gemini-3-flash-preview',
        ])));
        if (!empty($models)) {
            [$status, $res] = sekou_ask_gemini($payload, $config, $models, false, 18, 'summary', $uid > 0 ? $uid : null);
            if ($status === 200 && is_string($res)) {
                $data = json_decode($res, true);
                $sum = trim((string) ($data['candidates'][0]['content']['parts'][0]['text'] ?? ''));
                if ($sum !== '') {
                    return mb_substr($sum, 0, 2200);
                }
            }
        }
    }

    // Repli déterministe sans appel réseau (préserve les questions et points clés)
    $bullets = $existingSummary !== '' ? [trim($existingSummary)] : [];
    foreach ($olderMessages as $m) {
        if (($m['role'] ?? '') === 'user') {
            $uTxt = sekou_clean_message_for_context((string) ($m['content'] ?? ''), 160);
            if ($uTxt !== '') {
                $bullets[] = '- Demande : ' . str_replace("\n", ' ', $uTxt);
            }
        }
    }
    $fallback = implode("\n", $bullets);
    if (mb_strlen($fallback) > 2000) {
        $fallback = mb_substr($fallback, -2000);
    }
    return trim($fallback);
}

function sekou_recall_older_messages(array $olderMessages, string $query, int $limit = 3): array {
    if (empty($olderMessages) || trim($query) === '') {
        return [];
    }
    $tokens = array_values(array_unique(array_filter(
        preg_split('/[^\p{L}\p{N}_]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        fn($w) => mb_strlen($w) >= 3 && !in_array($w, ['dans', 'pour', 'avec', 'sans', 'plus', 'comment', 'pourquoi', 'donne', 'exemple', 'sekou'], true)
    )));
    if (empty($tokens)) {
        return [];
    }

    $scored = [];
    foreach ($olderMessages as $m) {
        $txt = mb_strtolower((string) ($m['content'] ?? ''));
        $hits = 0;
        foreach ($tokens as $tk) {
            if (mb_strpos($txt, $tk) !== false) {
                $hits++;
            }
        }
        if ($hits > 0) {
            $scored[] = ['score' => $hits, 'msg' => $m];
        }
    }
    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_map(fn($x) => $x['msg'], array_slice($scored, 0, max(1, $limit)));
}

function sekou_build_gemini_contents(array $recentMessages): array {
    $contents = [];
    foreach ($recentMessages as $m) {
        $role = ($m['role'] ?? 'user') === 'assistant' ? 'model' : 'user';
        $txt  = sekou_clean_message_for_context((string) ($m['content'] ?? ''), 6000);
        if ($txt === '') {
            continue;
        }
        if (empty($contents) && $role !== 'user') {
            continue; // Gemini exige que contents commence par 'user'
        }
        $lastIdx = count($contents) - 1;
        if ($lastIdx >= 0 && $contents[$lastIdx]['role'] === $role) {
            $contents[$lastIdx]['parts'][0]['text'] .= "\n\n" . $txt;
        } else {
            $contents[] = [
                'role'  => $role,
                'parts' => [['text' => $txt]],
            ];
        }
    }
    return $contents;
}

function sekou_prepare_conversation_context(
    PDO $pdo,
    string $convId,
    int $uid,
    string $message,
    array $config,
    bool $exists,
    int $recentWindow = 14
): array {
    $convState = [
        'summary'              => '',
        'summary_up_to_msg_id' => 0,
        'active_topic'         => '',
        'pending_question'     => '',
        'pending_options'      => [],
        'key_facts'            => [],
    ];
    $allMessages = [];

    if ($exists) {
        try {
            $stState = $pdo->prepare(
                'SELECT summary, summary_up_to_msg_id, active_topic, pending_question, pending_options, key_facts
                 FROM conversations
                 WHERE id = ? AND user_id = ?'
            );
            $stState->execute([$convId, $uid]);
            $row = $stState->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $opts  = json_decode((string) ($row['pending_options'] ?? '[]'), true);
                $facts = json_decode((string) ($row['key_facts'] ?? '[]'), true);
                $convState = [
                    'summary'              => (string) ($row['summary'] ?? ''),
                    'summary_up_to_msg_id' => (int) ($row['summary_up_to_msg_id'] ?? 0),
                    'active_topic'         => (string) ($row['active_topic'] ?? ''),
                    'pending_question'     => (string) ($row['pending_question'] ?? ''),
                    'pending_options'      => is_array($opts) ? $opts : [],
                    'key_facts'            => is_array($facts) ? $facts : [],
                ];
            }
        } catch (Throwable $e) {
            error_log('Conversation memory columns read fallback: ' . $e->getMessage());
        }

        // Lot 4 : chargement borné (60 derniers messages) + purge SQL des images base64 en RAM (messages originaux intacts en base)
        $stMsgs = $pdo->prepare(
            "SELECT id, role,
                    CASE WHEN position('[[SEKOU_RENDERED_IMAGE:' IN content) > 0
                         THEN regexp_replace(content, '\[\[SEKOU_RENDERED_IMAGE:[^\]]+\]\]', '[Image générée]', 'g')
                         ELSE content END AS content
             FROM (
                 SELECT id, role, content FROM messages
                 WHERE conversation_id = ?
                 ORDER BY id DESC LIMIT 60
             ) recent
             ORDER BY id ASC"
        );
        $stMsgs->execute([$convId]);
        $allMessages = $stMsgs->fetchAll(PDO::FETCH_ASSOC);
    }

    $total = count($allMessages);
    $recentMessages = $total > $recentWindow ? array_slice($allMessages, -$recentWindow) : $allMessages;
    $olderMessages  = $total > $recentWindow ? array_slice($allMessages, 0, $total - $recentWindow) : [];

    // Assure que recentMessages commence bien par un tour utilisateur
    while (!empty($recentMessages) && ($recentMessages[0]['role'] ?? '') !== 'user') {
        $shifted = array_shift($recentMessages);
        $olderMessages[] = $shifted;
    }

    $summary = $convState['summary'];
    if (!empty($olderMessages)) {
        $lastOlder = end($olderMessages);
        $lastOlderId = (int) ($lastOlder['id'] ?? 0);
        $unsummarized = array_values(array_filter(
            $olderMessages,
            fn($m) => (int) ($m['id'] ?? 0) > $convState['summary_up_to_msg_id']
        ));
        if (count($unsummarized) >= 6 && $lastOlderId > $convState['summary_up_to_msg_id']) {
            // Synthèse LLM par lots de 6+ messages anciens pour éviter un surcoût latence à chaque tour
            $summary = sekou_summarize_older_messages($unsummarized, $summary, $config, true, $uid);
            $convState['summary'] = $summary;
            $convState['summary_up_to_msg_id'] = $lastOlderId;
            try {
                $pdo->prepare(
                    'UPDATE conversations SET summary = ?, summary_up_to_msg_id = ? WHERE id = ? AND user_id = ?'
                )->execute([$summary, $lastOlderId, $convId, $uid]);
            } catch (Throwable $e) {
                error_log('Memory summary persist ignored: ' . $e->getMessage());
            }
        } elseif (!empty($unsummarized)) {
            // Pour un petit delta (< 6 messages), conserve les points clés en mémoire sans appel API bloquant
            $summary = sekou_summarize_older_messages($unsummarized, $summary, $config, false);
        }
    }

    $recalledOlder = sekou_recall_older_messages($olderMessages, $message, 3);
    $turnAnalysis  = sekou_analyze_turn($message, $allMessages, $convState);

    // Construction du bloc <conversation_memory> si pertinent
    $memoryParts = [];
    if ($summary !== '') {
        $memoryParts[] = "Résumé des échanges antérieurs :\n" . $summary;
    }
    if (!empty($convState['key_facts'])) {
        $memoryParts[] = "Informations retenues sur la demande/l'étudiant : " . implode(' | ', $convState['key_facts']);
    }
    $activeTopic = $convState['active_topic'] !== ''
        ? $convState['active_topic']
        : trim((string) ($turnAnalysis['active_topic'] ?? ''));
    if ($activeTopic !== '') {
        $convState['active_topic'] = $activeTopic;
        $memoryParts[] = "Sujet actif de la discussion : " . $activeTopic;
    }
    if (!empty($recalledOlder)) {
        $recalledTxt = [];
        foreach ($recalledOlder as $rm) {
            $who = ($rm['role'] ?? 'user') === 'assistant' ? 'Sekou' : 'Étudiant';
            $recalledTxt[] = "- {$who} : " . sekou_clean_message_for_context((string) ($rm['content'] ?? ''), 450);
        }
        $memoryParts[] = "Passages antérieurs retrouvés dans cette même conversation :\n" . implode("\n", $recalledTxt);
    }

    $memoryBlock = '';
    if (!empty($memoryParts)) {
        $memoryBlock = "<conversation_memory>\n" . implode("\n\n", $memoryParts) . "\n</conversation_memory>\n\n";
    }

    return [
        'conv_state'      => $convState,
        'history_all'     => $allMessages,
        'history_recent'  => $recentMessages,
        'gemini_contents' => sekou_build_gemini_contents($recentMessages),
        'turn_analysis'   => $turnAnalysis,
        'memory_block'    => $memoryBlock,
    ];
}

function sekou_save_conversation_state(
    PDO $pdo,
    string $convId,
    int $uid,
    array $nextState
): void {
    try {
        $st = $pdo->prepare(
            'UPDATE conversations
             SET active_topic = ?, pending_question = ?, pending_options = ?::jsonb, key_facts = ?::jsonb
             WHERE id = ? AND user_id = ?'
        );
        $st->execute([
            mb_substr((string) ($nextState['active_topic'] ?? ''), 0, 255),
            (string) ($nextState['pending_question'] ?? ''),
            json_encode(array_values($nextState['pending_options'] ?? []), JSON_UNESCAPED_UNICODE),
            json_encode(array_values($nextState['key_facts'] ?? []), JSON_UNESCAPED_UNICODE),
            $convId,
            $uid,
        ]);
    } catch (Throwable $e) {
        error_log('Conversation state save ignored: ' . $e->getMessage());
    }
}
