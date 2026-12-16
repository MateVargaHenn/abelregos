# Adminhitelesítés

Az első verzió egy konfigurált adminfiókot használ, adatbázis nélkül.
A jelszó hash-e a szerveren marad. Az azonosítást a PHP session tárolja,
a böngészőben csak a HttpOnly sessioncookie található.

## Helyi indítás

1. A `backend/` mappában futtasd: `composer install`.
2. Másold a `.env.example` fájlt `.env` néven, és állítsd be az `ADMIN_EMAIL` értékét.
3. Futtasd: `composer password:hash`. Add meg a jelszót a programnak, majd a kiírt
   hash-t másold az `ADMIN_PASSWORD_HASH` értékéhez, egyszeres idézőjelek közé.
   A jelszót a Composer saját terminálos bekérése kezeli; 12–72 bájt hosszú lehet.
4. Indítsd a backendet: `composer start`.
5. A `frontend/` mappában: `npm ci`, majd `npm run start:admin`.
6. Nyisd meg: `http://localhost:4201`.

A hash-generátor közvetlenül is futtatható: `php bin/hash-password.php`.
Ennél a változatnál a beírt jelszó látható lehet a terminálban.
A Composer-parancshoz Composer 2.5 vagy újabb szükséges.

A fejlesztői proxy a `/api/**` kéréseket a `http://localhost:8080` backendhez
továbbítja. A frontend és a cookie így ugyanazon az originen működik, külön
CORS-beállítás nélkül. Mindkét oldalon a `localhost` nevet használd.

## Végpontok

| Metódus | Útvonal | Működés |
| --- | --- | --- |
| GET | `/api/health` | Nyilvános állapotellenőrzés, adminsession nélkül. |
| GET | `/api/admin/auth/csrf` | Anonim session és hozzá kötött CSRF-token. |
| POST | `/api/admin/auth/login` | JSON `{ "email": "…", "password": "…" }`, CSRF-fejléccel. |
| GET | `/api/admin/auth/session` | Bejelentkezett admin és az aktuális CSRF-token; egyébként 401. |
| POST | `/api/admin/auth/logout` | Session törlése, cookie lejáratása; CSRF-fejléc szükséges. |

A CSRF-fejléc neve `X-CSRF-Token`. A tokent az Angular memóriában tartja,
és a bejelentkezés, illetve kijelentkezés előtt lekéri. Sikeres belépéskor
a sessionazonosító és a CSRF-token is megváltozik. Az Angular guard oldalfrissítéskor
a szervertől ellenőrzi a munkamenetet. A hitelesítéshez nincs böngészőtárhely-használat.

Az `AdminAuthenticationMiddleware` minden `/api/admin` alatti kérést véd;
csak a CSRF-lekérés és a login érhető el anonim módon. Az új adminvégpontokat
is ezen prefix alá kell felvenni. A route guard a felület navigációját szabályozza;
a hozzáférést a backend ellenőrzi. A módosító admin API-khoz CSRF-token szükséges.

## Beállítások és korlátok

- `APP_ENV=local`: HTTP-s helyi fejlesztés, `abel_admin` nevű HttpOnly cookie.
  Minden más érték, illetve a változó hiánya HTTPS-hez való `Secure` cookie-t ad
  `__Host-abel_admin` néven, `Path=/`, Domain nélkül.
- Mindkét környezetben `SameSite=Strict`, strict session ID-ellenőrzés és
  `Cache-Control: no-store` érvényes. Ez az azonos domainen kiszolgált adminhoz készült.
- 30 perc inaktivitás vagy a belépéstől számított 8 óra után új bejelentkezés kell.
  Az admin e-mail-címének vagy jelszóhash-ének változása is visszavonja a sessionöket.
- 15 perces időablakban legfeljebb 5 belépési kísérlet engedélyezett IP-címenként,
  összesen pedig 30. A sikeres kísérletek is beleszámítanak. A túllépés 429 választ
  és `Retry-After` fejlécet ad. Új cookie nem nullázza a korlátot.
- A sessionök és a zárolással védett próbálkozásszámláló a `backend/var/` alatt
  keletkeznek. A PHP folyamatnak írási jog kell ehhez a mappához. A build kihagyja
  a futásidejű adatokat és a teszteket. Opcionálisan az `ADMIN_STORAGE_PATH`
  abszolút elérési úttal külön, webrooton kívüli írható mappára állítható.
- Az IP-cím a PHP `REMOTE_ADDR` értékéből származik; a kliens által küldött
  forwarding fejlécek nem írják felül. Reverse proxy bevezetésekor ennek megbízható
  konfigurációja külön feladat.
- Ez egy szerverre és egy adminra készült alap. Több szerver vagy admin esetén
  közös session-/korláttároló és felhasználói adatbázis szükséges.

## Ellenőrzés

```text
backend/:  composer test
frontend/: npm run test:admin
frontend/: npm run build:admin
```

A PHP integrációs teszt külön helyi szervert és ideiglenes tárhelyet használ;
nem módosítja a saját adminfiókodat vagy futó sessionjeidet.
A tesztek lefedik a cookie attribútumait, a CSRF-védelmet, a sessionazonosító
cseréjét, a belépést/kilépést, a lejáratot és a próbálkozáskorlátot.
