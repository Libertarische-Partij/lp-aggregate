# LP Aggregate

Haalt automatisch nieuwe artikelen en evenementen op van Libertair Perspectief, Koerbagh Instituut en Mises Nederland en zet ze op stemlp.nl als doorverwijzing: titel, datum, afbeelding en locatie hier, de volledige tekst op de bronsite. Instellingen: *Instellingen → LP Aggregate*.

Onderdeel van de website [stemlp.nl](https://stemlp.nl) van de Libertaire Partij.

## Installeren

Download `lp-aggregate.zip` bij de [nieuwste release](https://github.com/Libertarische-Partij/lp-aggregate/releases/latest) en upload die in WordPress via **Plugins → Nieuwe toevoegen → Uploaden**.

## Updates

De plugin haalt updates zelf van GitHub (kop `Update URI` in `lp-aggregate.php`, code in `includes/github-updater.php`). Staat er een nieuwe release op GitHub, dan toont WordPress binnen zes uur "update beschikbaar"; via **Dashboard → Updates → Opnieuw controleren** meteen. Bijwerken gaat met één klik, zoals bij elke andere plugin-update.

## Nieuwe versie uitbrengen

1. Pas de code aan en verhoog het versienummer in `lp-aggregate.php` (kop *Version* én de versieconstante).
2. Commit en push naar `main`. Zet in de commitboodschap wat er is veranderd; dat wordt de toelichting bij de release.
3. De workflow *Release* ziet het nieuwe versienummer, maakt `lp-aggregate.zip` en zet die in een GitHub-release (`v` + versie). Daarna biedt WordPress de update aan.

Pushes zonder nieuw versienummer maken geen release.

## Licentie

GPL-2.0-or-later
