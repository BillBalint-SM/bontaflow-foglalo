# Foglaló telepítése hagyományos PHP tárhelyre

A Foglaló sima PHP 8.1 vagy újabb (az `mbstring` bővítménnyel), adatbázis és Composer nélkül. Ez az útmutató
kezelőfelületes megosztott tárhelyekre szól (cPanel, DirectAdmin vagy hasonló), ahol fájlt tölthetsz fel, megadhatod egy
domain webgyökerét és időzített feladatot (cron) vehetsz fel. Számolj körülbelül 30 perccel.

Ami kell: egy domain vagy aldomain a foglalóoldalnak (HTTPS-sel), egy e-mail-fiók a tárhelyen a levélküldéshez, SSH- vagy
terminálhozzáférés a tárhelyen (vagy PHP 8.1+ a saját gépeden; ha egyik sincs, lásd a 3. lépés "Terminál nélkül" részét), és
ha szeretnéd, annak a naptárnak a titkos iCal-címe, amelynek foglalt időpontjai szabadok maradjanak.

## 1. Fájlok feltöltése

1. Csomagold ki a `foglalo-<verzió>.zip` fájlt a gépeden. Egy mappát kapsz benne `public/`, `src/`, `bin/` és ez az útmutató.
2. Töltsd fel az egész mappát a tárhelyedre a webmappák **mellé**, nem beléjük, például `/path/to/foglalo/`.
3. A kezelőfelületen állítsd a foglaló domain vagy aldomain **dokumentumgyökerét (webgyökerét)** a benne lévő `public`
   mappára, például `/path/to/foglalo/public`. Csak a `public/` érhető el a weben: a kód, a beállítások és a
   foglalások egy szinttel feljebb maradnak, kívül.
4. Válassz ennek a domainnek PHP 8.1 vagy újabb verziót, és győződj meg róla, hogy az `mbstring` és az `openssl` be van kapcsolva (alapból be van).

Ha a tárhelyed nem tudja egy mappára irányítani a domaint, ez az eszköz nem illik hozzá: a beállítások és a foglalások soha nem lehetnek a webgyökér alatt.

## 2. Beállítások és adatmappa

1. Hozz létre a foglalásoknak egy mappát a `public/`-on **kívül**, például `/path/to/foglalo-data/` (a PHP-felhasználónak írnia kell tudnia bele).
2. Másold a `config.example.json` fájlt `config.json` néven a projektmappába (`/path/to/foglalo/config.json`, szintén a `public/`-on kívül).
3. Szerkeszd a `config.json` fájlt, legalább ezeket állítsd be:

| Beállítás | Mit írj bele |
| --- | --- |
| `provider_name` | A neved vagy a vállalkozásod neve |
| `contact_url` | Egy oldal, ahol elérhetnek (az adatkezelési tájékoztató is ezt használja) |
| `base_url` | A foglalóoldal nyilvános címe `https://`-sel és záró `/`-rel |
| `owner_email` | Ide kapsz értesítést minden foglalásról |
| `data_file` | A foglalások fájljának teljes útvonala, például `/path/to/foglalo-data/bookings.json` |
| `timezone`, `service_name`, `duration_minutes`, `weekdays`, `start_time`, `end_time` | A nyitvatartási szabályaid |
| `smtp` | A levelezőfiókod: `host`, `port`, `encryption` (`ssl` vagy `starttls`), `username`, `password`, `from` (az alakját az `smtp_example` mutatja) |
| `busy_ical_url` | A naptárad titkos iCal-címe, vagy hagyd üresen |

Minden másnak működő alapértéke van. A `README.md` minden beállítást felsorol.

## 3. Üzemeltetői jelszó

Az üzemeltetői jelszót (a `<címed>/?a=admin` oldalhoz) a tárhely termináljáról vagy SSH-n állítsd be:

```
php /path/to/foglalo/bin/password.php /path/to/foglalo/config.json
```

Kétszer kéri a jelszót, és csak a lenyomatát (hash) tárolja a `config.json`-ban.

**Terminál nélkül:** ha a saját gépeden fut PHP 8.1+, ott futtasd ugyanezt a parancsot a `config.json` egy másolatán, majd
töltsd fel újra a fájlt. Ha nem, vegyél fel a kezelőfelületen egy **egyszeri** cron-feladatot, amely a következő percekben lefut:

```
echo 'a-jelszavad' | php /path/to/foglalo/bin/password.php /path/to/foglalo/config.json
```

A jelszó nem tartalmazhat aposztrófot (`'`), mert a sor aposztrófok közé teszi. A cPanel-szerű kezelőfelületeken a cron-feladat
ismétlődik, ezért percenkéntre állítsd, és törölj rögtön, miután egyszer lefutott (a kétszeri futás nem árt: csak ugyanannak a jelszónak egy új hasht írja).

Amint lefutott (az `operator_password_hash` beállítás kitöltődött), **azonnal töröld ezt a cron-sort**: a kezelőfelület
olvasható formában mutatja ott a jelszót. Olyan jelszót válassz, amelyet máshol nem használsz. A 4. lépés ellenőrzéséhez sem
kell terminál: használd az üzemeltetői oldal "Beállítás-ellenőrzés" nézetét.

## 4. A beállítások ellenőrzése

```
php /path/to/foglalo/bin/setup.php /path/to/foglalo/config.json --lang=hu --mail
```

Soronként egy ellenőrzést ír ki, minden `[Hiba]` mellé a javításával, és csak akkor 0 a kilépési kód, ha nincs piros sor.
A `--mail` tesztlevelet küld az `owner_email` címre. Ismételd, amíg minden zöld. Ugyanez a lista az üzemeltetői oldalon is
megvan (`?a=admin`, "Beállítás-ellenőrzés"). Az "időzített feladat" sor addig piros, amíg az 5. lépés egyszer le nem futott.

## 5. Az időzített feladat (cron)

Vegyél fel egy cron-feladatot a kezelőfelületen, 5 percenként:

```
*/5 * * * * php /path/to/foglalo/bin/job.php /path/to/foglalo/config.json
```

Törli a régi foglalásokat, napi mentést készít, frissíti a naptármásolatot, felszabadítja a lejárt tartásokat, újrapróbálja a
sikertelen leveleket és elküldi az emlékeztetőket. Ha a kezelőfelület több PHP-verziót kínál, használd a PHP 8.1+ program
általa mutatott teljes útvonalát. Öt perc múlva futtasd újra az ellenőrzést.

## 6. Próbáld ki

Nyisd meg a foglalóoldal címét, foglalj egy időpontot a saját e-mail-címeddel, nyisd meg a levélben kapott kezelőlinket, és mondd le.
Nyisd meg a `?a=privacy` oldalt (minden oldal alján az "Adatkezelés" link): ez egy **sablon**, a beállításaidból kitöltve.
Olvasd át, igazítsd a tényleges működésedhez, és ellenőriztesd; nem jogi tanács.

## Frissítés

Előbb olvasd el az új `CHANGELOG.md`-t. Utána **töröld** a régi `public/`, `src/` és `bin/` mappát, és töltsd fel az
újakat; a `config.json` és az adatmappa maradjon. Ne a régi mappák fölé tölts fel: az új verzióból már hiányzó fájl ott
maradna, és egy ottmaradt szövegfájl minden oldalt leállíthat. Utána futtasd az ellenőrzést.
