<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Http\UploadedFile;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * Company logo for documents (D-150, O-010): uploaded by those who maintain the organisation, accepted only as a real
 * PNG/JPEG, rewritten by the server (margin trimmed, at most 900 × 300 px, metadata dropped), kept with the company
 * under tenant isolation, never written into an audit row.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(1);
    AccessFixtures::roles($this->t);
});

/** A 2000 × 1000 PNG on a transparent page with a 600 × 300 navy box in the middle: the box is what must remain. */
function logoPng(): string
{
    $img = imagecreatetruecolor(2000, 1000);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 0, 127));
    imagefilledrectangle($img, 700, 350, 1299, 649, (int) imagecolorallocate($img, 23, 37, 84));
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

function logoUpload(object $test, string $company, int $version, UploadedFile $file)
{
    return spa($test)->put("/api/v1/core/companies/{$company}/logo", ['logo' => $file], ['If-Match' => '"'.$version.'"']);
}

it('takes a real image, trims and scales it, serves it as PNG and keeps the bytes out of the audit (D-150)', function () {
    orgUser($this, $this->t, 'SUP');
    $company = spa($this)->getJson("/api/v1/query/core.companies?filter[id]={$this->t['company']}")->assertOk()->json('data.0');
    expect($company['hasLogo'])->toBeFalse();

    $after = logoUpload($this, $company['id'], $company['version'], UploadedFile::fake()->createWithContent('logo.png', logoPng()))
        ->assertOk()->assertJsonPath('data.hasLogo', true)->json('data');
    $res = spa($this)->get("/api/v1/core/companies/{$company['id']}/logo")->assertOk()->assertHeader('Content-Type', 'image/png');
    // scoped bytes: never kept by the browser, so the next reader's scope check always runs
    expect((string) $res->headers->get('Cache-Control'))->toContain('no-store');
    $png = $res->getContent();
    $size = getimagesizefromstring((string) $png);
    // the transparent margin is gone and the 2:1 box is scaled into 900 × 300
    expect([$size[0], $size[1], $size[2]])->toBe([600, 300, IMAGETYPE_PNG]);

    // the audit records the change with the image's size, never its bytes
    $audit = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select detail::text as detail from audit_events where action = 'company.logo_updated' and entity_id = ?", [$company['id']]));
    expect(json_decode((string) $audit->detail, true))->toMatchArray(['width' => 600, 'height' => 300])
        ->and(strlen((string) $audit->detail))->toBeLessThan(200);

    // removed with If-Match: documents print without it
    spa($this)->deleteJson("/api/v1/core/companies/{$company['id']}/logo", [], ['If-Match' => '"'.$after['version'].'"'])->assertOk()->assertJsonPath('data.hasLogo', false);
    spa($this)->get("/api/v1/core/companies/{$company['id']}/logo")->assertNotFound();
})->group('integration', 'master');

it('refuses what is not a PNG or JPEG image, a stale version, and users who do not maintain the organisation (D-150)', function () {
    orgUser($this, $this->t, 'SUP');
    $company = spa($this)->getJson("/api/v1/query/core.companies?filter[id]={$this->t['company']}")->assertOk()->json('data.0');
    $id = $company['id'];
    $v = $company['version'];
    // the name says PNG, the content does not
    logoUpload($this, $id, $v, UploadedFile::fake()->createWithContent('logo.png', 'not an image'))->assertStatus(422)->assertJsonValidationErrors('logo');
    // an SVG (it could carry script) is not accepted
    logoUpload($this, $id, $v, UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>x</script></svg>'))
        ->assertStatus(422)->assertJsonValidationErrors('logo');
    // larger than 2 MB
    logoUpload($this, $id, $v, UploadedFile::fake()->create('big.png', 2100, 'image/png'))->assertStatus(422)->assertJsonValidationErrors('logo');
    // an old version
    logoUpload($this, $id, $v + 5, UploadedFile::fake()->createWithContent('logo.png', logoPng()))->assertStatus(412);

    // a planner reads the organisation but does not maintain it
    orgUser($this, $this->t, 'PPC');
    logoUpload($this, $id, $v, UploadedFile::fake()->createWithContent('logo.png', logoPng()))->assertForbidden();
    spa($this)->get("/api/v1/core/companies/{$id}/logo")->assertNotFound(); // none uploaded

    // a user scoped to another company of the tenant does not read this company's logo
    orgUser($this, $this->t, 'SUP');
    $fresh = spa($this)->getJson("/api/v1/query/core.companies?filter[id]={$id}")->json('data.0');
    logoUpload($this, $id, $fresh['version'], UploadedFile::fake()->createWithContent('logo.png', logoPng()))->assertOk();
    $second = spa($this)->postJson('/api/v1/core/companies', ['code' => 'CO2', 'legalName' => 'Second company'])->assertCreated()->json('data.id');
    orgUser($this, $this->t, 'AUD', ['COMPANY', $second]);
    spa($this)->get("/api/v1/core/companies/{$id}/logo")->assertNotFound();
    orgUser($this, $this->t, 'AUD', ['COMPANY', $this->t['company']]);
    spa($this)->get("/api/v1/core/companies/{$id}/logo")->assertOk();
    // a plant-scoped reader reads the parent company as the company list shows it, logo included (Codex on #121)
    orgUser($this, $this->t, 'AUD', ['PLANT', $this->t['plants'][0]]);
    spa($this)->get("/api/v1/core/companies/{$id}/logo")->assertOk();

    // another tenant never sees the company or its logo
    $other = TenantFixtures::provision(1);
    AccessFixtures::roles($other);
    orgUser($this, $other, 'SUP');
    spa($this)->get("/api/v1/core/companies/{$id}/logo")->assertNotFound();
})->group('integration', 'master');

it('scales a detailed image down until it fits the stored limit instead of failing in the database (Codex on #121)', function () {
    orgUser($this, $this->t, 'SUP');
    $company = spa($this)->getJson("/api/v1/query/core.companies?filter[id]={$this->t['company']}")->assertOk()->json('data.0');
    $img = imagecreatetruecolor(900, 300);
    mt_srand(7);
    for ($x = 0; $x < 900; $x++) {
        for ($y = 0; $y < 300; $y++) {
            imagesetpixel($img, $x, $y, mt_rand(0, 0xFFFFFF));
        }
    }
    ob_start();
    imagepng($img);
    logoUpload($this, $company['id'], $company['version'], UploadedFile::fake()->createWithContent('busy.png', (string) ob_get_clean()))->assertOk();
    $png = (string) spa($this)->get("/api/v1/core/companies/{$company['id']}/logo")->assertOk()->getContent();
    expect(strlen($png))->toBeLessThanOrEqual(512 * 1024)->and(getimagesizefromstring($png)[0])->toBeLessThan(900);
})->group('integration', 'master');
