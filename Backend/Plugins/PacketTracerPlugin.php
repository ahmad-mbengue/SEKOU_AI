<?php
// Plugin 7 : Cisco Packet Tracer & Topologies Réseaux (Routeurs, Switches, VLAN, OSPF, NAT, ACL, CLI IOS)
require_once __DIR__ . '/PluginInterface.php';

final class PacketTracerPlugin implements SekouPluginInterface {
    public function getId(): string {
        return 'packet_tracer';
    }

    public function getMeta(): array {
        return [
            'id'              => 'packet_tracer',
            'name'            => 'Cisco Packet Tracer & Réseaux',
            'tagline'         => 'Topologies Cisco (routeurs, switches, VLAN, câbles Série/Droit/Croisé) + CLI IOS',
            'description'     => 'Dessine des topologies réseau fidèles à Cisco Packet Tracer (Routeurs, Switches L2/L3, PC, Serveurs, Pare-feu ASA, Wi-Fi, Cloud, zones VLAN, câbles droit/croisé/série/fibre, pastilles UP/DOWN, ports Fa0/0/G0/1) avec configurations CLI Cisco IOS prêtes à copier.',
            'category'        => 'Réseaux & Télécoms ESP',
            'default_enabled' => true,
            'sample_prompt'   => 'Crée une topologie Cisco Packet Tracer Router-on-a-Stick avec 1 routeur R1 (2911), 1 switch SW1 (2960), VLAN 10 (Étudiants) et VLAN 20 (Profs), 2 PC par VLAN, un serveur DHCP/DNS et les commandes CLI IOS complètes.',
        ];
    }

    public function shouldTrigger(string $message, array $context = []): bool {
        $netRegex = '/\b(?:packet\s*tracer|cisco|routeur(?:s)?|router(?:s)?|switch(?:es)?|commutateur(?:s)?|vlan(?:s)?|inter[- ]?vlan|router[- ]on[- ]a[- ]stick|trunk|802\.1q|ospf|eigrp|bgp|rip(?:v2)?|stp|spanning[- ]tree|etherchannel|hsrp|vrrp|nat|pat|acl|dhcp|dmz|pare[- ]?feu|firewall|asa\s*\d*|topologie\s+r[eé]seau|architecture\s+r[eé]seau|sch[eé]ma\s+r[eé]seau|sous[- ]?r[eé]seau(?:x)?|point\s+d\'?acc[eè]s|fa\d+\/\d+|g(?:ig)?\d+\/\d+|s\d+\/\d+\/\d+|2960|2911|1941|3560|isr\d+|sekou_network)\b/iu';
        if (preg_match($netRegex, $message) === 1) {
            return true;
        }

        // Suivi conversationnel ("Refais la topologie", "Ajoute un routeur", "Corrige le schéma", etc.)
        if (preg_match('/\b(?:topologie|sch[eé]ma|r[eé]seau|c[aâ]blage|config(?:uration)?|cli|ios|refais|recommence|corrige|ajoute|modifie|affiche|dessine)\b/iu', $message) === 1) {
            $ctxParts = [];
            if (!empty($context['active_topic']) && is_string($context['active_topic'])) {
                $ctxParts[] = $context['active_topic'];
            }
            if (!empty($context['rag_query']) && is_string($context['rag_query'])) {
                $ctxParts[] = $context['rag_query'];
            }
            if (!empty($context['history']) && is_array($context['history'])) {
                foreach (array_slice($context['history'], -4) as $h) {
                    if (is_array($h) && !empty($h['content'])) {
                        $ctxParts[] = mb_substr((string) $h['content'], 0, 500);
                    }
                }
            }
            $ctxBlob = implode("\n", $ctxParts);
            if ($ctxBlob !== '' && preg_match($netRegex, $ctxBlob) === 1) {
                return true;
            }
        }

        return false;
    }

    public function execute(string $message, array $context = []): ?array {
        $block = "<plugin_context plugin=\"packet_tracer\">\n"
            . "PLUGIN ACTIF : Cisco Packet Tracer & Topologies Réseaux (moteur graphique natif style Packet Tracer + panneau CLI Cisco IOS).\n"
            . "Lorsque l'étudiant demande une topologie réseau, un câblage Cisco, un TP Packet Tracer (VLAN, Router-on-a-Stick, OSPF, RIP, NAT, DHCP, DMZ, WAN, Wi-Fi…), génère OBLIGATOIREMENT un bloc JSON valide entre [[SEKOU_NETWORK]] et [[/SEKOU_NETWORK]] :\n"
            . "[[SEKOU_NETWORK]]\n"
            . "{\n"
            . "  \"title\": \"Topologie Router-on-a-Stick — VLAN 10 & VLAN 20\",\n"
            . "  \"devices\": [\n"
            . "    {\"id\":\"R1\",\"type\":\"ROUTER\",\"model\":\"2911\",\"ip\":\"192.168.10.1 / .20.1\",\"x\":3,\"y\":1},\n"
            . "    {\"id\":\"SW1\",\"type\":\"SWITCH\",\"model\":\"2960\",\"x\":3,\"y\":2},\n"
            . "    {\"id\":\"PC0\",\"type\":\"PC\",\"label\":\"PC0 (VLAN 10)\",\"ip\":\"192.168.10.10/24\",\"x\":1,\"y\":3},\n"
            . "    {\"id\":\"PC1\",\"type\":\"PC\",\"label\":\"PC1 (VLAN 10)\",\"ip\":\"192.168.10.11/24\",\"x\":2,\"y\":3},\n"
            . "    {\"id\":\"PC2\",\"type\":\"PC\",\"label\":\"PC2 (VLAN 20)\",\"ip\":\"192.168.20.10/24\",\"x\":4,\"y\":3},\n"
            . "    {\"id\":\"SRV1\",\"type\":\"SERVER\",\"label\":\"DHCP / DNS\",\"ip\":\"192.168.20.2/24\",\"x\":5,\"y\":3}\n"
            . "  ],\n"
            . "  \"links\": [\n"
            . "    {\"from\":\"R1\",\"from_port\":\"G0/0\",\"to\":\"SW1\",\"to_port\":\"G0/1\",\"cable\":\"straight\",\"label\":\"Trunk 802.1Q\",\"status\":\"up\"},\n"
            . "    {\"from\":\"SW1\",\"from_port\":\"Fa0/1\",\"to\":\"PC0\",\"to_port\":\"Fa0\",\"cable\":\"straight\",\"status\":\"up\"},\n"
            . "    {\"from\":\"SW1\",\"from_port\":\"Fa0/2\",\"to\":\"PC1\",\"to_port\":\"Fa0\",\"cable\":\"straight\",\"status\":\"up\"},\n"
            . "    {\"from\":\"SW1\",\"from_port\":\"Fa0/11\",\"to\":\"PC2\",\"to_port\":\"Fa0\",\"cable\":\"straight\",\"status\":\"up\"},\n"
            . "    {\"from\":\"SW1\",\"from_port\":\"Fa0/24\",\"to\":\"SRV1\",\"to_port\":\"Fa0\",\"cable\":\"straight\",\"status\":\"up\"}\n"
            . "  ],\n"
            . "  \"zones\": [\n"
            . "    {\"label\":\"VLAN 10 · Étudiants (192.168.10.0/24)\",\"color\":\"#dbeafe\",\"devices\":[\"PC0\",\"PC1\"]},\n"
            . "    {\"label\":\"VLAN 20 · Profs & Services (192.168.20.0/24)\",\"color\":\"#fef3c7\",\"devices\":[\"PC2\",\"SRV1\"]}\n"
            . "  ],\n"
            . "  \"configs\": {\n"
            . "    \"R1\": \"enable\\nconfigure terminal\\nhostname R1\\ninterface GigabitEthernet0/0\\n no shutdown\\ninterface GigabitEthernet0/0.10\\n encapsulation dot1Q 10\\n ip address 192.168.10.1 255.255.255.0\\ninterface GigabitEthernet0/0.20\\n encapsulation dot1Q 20\\n ip address 192.168.20.1 255.255.255.0\\nend\\nwrite memory\",\n"
            . "    \"SW1\": \"enable\\nconfigure terminal\\nhostname SW1\\nvlan 10\\n name Etudiants\\nvlan 20\\n name Profs\\ninterface GigabitEthernet0/1\\n switchport mode trunk\\ninterface range FastEthernet0/1-2\\n switchport mode access\\n switchport access vlan 10\\nend\\nwrite memory\"\n"
            . "  }\n"
            . "}\n"
            . "[[/SEKOU_NETWORK]]\n"
            . "Types d'équipements Cisco Packet Tracer supportés :\n"
            . "- `ROUTER` (ex. 2911, 1941, ISR4321), `SWITCH` (ex. 2960), `L3_SWITCH` (ex. 3560, 3650), `FIREWALL` (ex. ASA 5506-X), `CLOUD` (WAN / Internet / ISP), `AP` (Point d'accès Wi-Fi / WLC), `SERVER` (DHCP, DNS, Web, Mail, FTP), `PC`, `LAPTOP`, `PHONE` (VoIP Cisco), `PRINTER`, `HUB`.\n"
            . "Types de câbles Packet Tracer (`cable`) :\n"
            . "- `straight` (Copper Straight-Through : noir continu — ex. Switch↔PC, Switch↔Routeur, Switch↔Serveur)\n"
            . "- `crossover` (Copper Cross-Over : noir pointillé — ex. Switch↔Switch, Routeur↔Routeur Ethernet, PC↔PC)\n"
            . "- `serial` (Serial DCE/DTE : rouge zigzag — liaisons WAN entre routeurs S0/0/0, ajoute `\"dce\":\"from\"` si besoin)\n"
            . "- `fiber` (Fibre optique : orange), `console` (bleu cyan), `wireless` (Wi-Fi ondes pointillées).\n"
            . "Statut des voyants de ports (`status`) : `up` (triangles verts), `stp` (orange convergence/bloqué), `down` (rouge éteint).\n"
            . "Règles de placement (grille `x` = 1..8 de gauche à droite, `y` = 1..4 de haut en bas) :\n"
            . "- Place le Cloud / Internet / Routeurs WAN en `y: 1`, les Pare-feu / Switches cœur en `y: 2`, les Switches d'accès / AP en `y: 2` ou `y: 3`, et les PC / Laptops / Serveurs en `y: 3` ou `y: 4`.\n"
            . "- Remplis `configs` avec les vraies commandes CLI Cisco IOS (`enable`, `conf t`, interfaces, routage, VLANs, ACL, `write memory`) dès que c'est pertinent pour le TP : l'utilisateur pourra cliquer sur chaque équipement ou sur le bouton `CLI Cisco` pour les copier en un clic.\n"
            . "- Ne dessine PAS de diagramme Mermaid ou ASCII à la place de [[SEKOU_NETWORK]] ; accompagne le schéma d'un tableau d'adressage IP clair et d'explications pédagogiques.\n"
            . "</plugin_context>\n\n";

        return [
            'plugin_id'     => $this->getId(),
            'plugin_name'   => 'Cisco Packet Tracer',
            'summary'       => 'Topologie réseau & CLI Cisco IOS',
            'context_block' => $block,
        ];
    }
}
