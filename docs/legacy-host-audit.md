# What still depends on the Yii host

An audit of clas-api, prompted by the deployment plan: the API becomes
`api.canadianlandaccess.com` and the Next.js site takes
`canadianlandaccess.com`. That second part is the dangerous one. The Yii
application currently *is* `canadianlandaccess.com`, so everything reading a
file from "the website" is reading from it, and on cutover day that hostname
starts answering from a server with none of those files.

Nothing here fails loudly. Every one of these degrades to a missing image or
a missing shape, which is exactly the kind of breakage that ships.

Of the five findings, four are settled. The fifth — where the photo files
themselves live — is the one still needing a decision, though the clients
have been taken out of its way.

---

## 1. Published boundaries — fixed

`kml_url` pointed into the Yii web root. The 3,186 KML files are now
converted to GeoJSON ahead of time and served by the website itself, and the
API returns `boundary_url` instead. `kml_url` has been removed.

**App developer:** read `boundary_url`. See `docs/app-api-changes.md`, which
is written to be forwarded as it stands. This is a breaking change and it
lands when this API deploys, not at the cutover.

## 2. Email images — fixed, but needs to stay fixed

`resources/views/components/mail/layout.blade.php` builds five absolute
URLs from `clas.legacy_web_url`:

```
/img/logo.jpg
/img/mailer/clas-email-header.png
/img/mailer/facebook-2.png
/img/mailer/instagram-2.png
/img/mailer/twitter-2.png
```

These were missing from the new site. They have been copied into its
`public/`, so the paths now resolve there — 28 KB in total.

Why it matters more than it looks: **every CLAS email ever delivered points
at these same URLs.** Breaking them does not only affect new mail, it
reaches backwards into inboxes going back years. The paths are therefore
load-bearing and must not be "tidied" when the site is restyled, however odd
`/img/mailer/` looks next to the new design.

`docs/deploy-dev.md` already stated this as a requirement; the files simply
had not been put there yet.

## 3. Property photos — the clients no longer care, but the files still have to move

Two halves to this one, and only one of them is done.

**Done: the clients no longer build photo paths.** `photos` used to come back
as bare file names, leaving every client to assemble
`/uploads/photos/<land_id>/list_<name>` against whatever it believed "the
website" to be. The listing endpoints now return whole URLs instead:

```json
"photos": [
  {
    "name": "7b1c….jpg",
    "thumbnail_url": "https://…/uploads/photos/8202/list_7b1c….jpg",
    "url":           "https://…/uploads/photos/8202/detail_7b1c….jpg",
    "original_url":  "https://…/uploads/photos/8202/7b1c….jpg"
  }
]
```

The management endpoints' photo rows gained the same three URLs beside the
`photo_name` they already carried — the name stays, because `delete-photos`
identifies a photo by it.

The base is `clas.uploads.photos_url` / `PHOTOS_URL`, defaulting to the Yii
root for as long as that is where the files are. **Moving the photos is now
one environment value and no client release.** That was the whole point.

**Done: writing goes through a disk, not a path.** `manage-listings/upload-photos`
used to write into the Yii web root directly, which works only because the
two applications share a host. It now writes through a filesystem disk —
`PHOTOS_DISK`, defined in `config/filesystems.php` — so pointing it at an
S3-compatible store is configuration. The derived sizes are encoded in memory
rather than written to paths, because GD can only read and write local files
and a remote disk has none.

So both halves of the mechanism are now configuration:

| | setting | today |
|---|---|---|
| written to | `PHOTOS_DISK` | `photos`, local, the Yii web root |
| read from | `PHOTOS_URL` | the Yii host's `/uploads/photos` |

A `photos_s3` disk is defined and waiting beside the local one, for AWS, R2,
Spaces or MinIO. Switching to it is:

1. `composer require league/flysystem-aws-s3-v3` — **not installed yet**, on
   purpose: it pulls in the AWS SDK, and it is the wrong dependency if the
   answer turns out to be Vercel Blob, which is not S3-compatible. Selecting
   the disk without it fails loudly with a class-not-found error, not quietly.
2. Fill in `PHOTOS_S3_*` in `.env`. Each falls back to its `AWS_*` equivalent,
   so one bucket for everything needs no duplication.
3. Point `PHOTOS_URL` at the bucket's public base. This is the step that is
   easy to forget, because writes will work without it and every URL handed
   to a client will still name the old host.
4. Copy the existing files across.
5. `PHOTOS_DISK=photos_s3`.

Two traps worth knowing before step 2. The disk sends a public-read ACL, and
buckets with ACLs disabled — now the AWS default, and the only way R2 works —
reject it, so that line comes out and the bucket gets a policy instead. And
R2 and MinIO both need `PHOTOS_S3_ENDPOINT`, MinIO also
`PHOTOS_S3_PATH_STYLE=true`.

**Deferred, 16 December 2026.** Suresh's call, and nothing is blocked by it:
the clients read URLs and the writes go through a disk, so the answer is two
environment values whenever it is wanted.

One deadline to keep in view. Photos keep working for exactly as long as
something serves them at `PHOTOS_URL`, which today is the Yii host under its
current name. **The cutover takes that name away.** So either the files move
before cutover, or the old box keeps a hostname of its own and `PHOTOS_URL`
points there — and that second option costs almost nothing, which is what
makes the deadline soft rather than hard. Decide which of those two, and the
real decision can wait as long as you like.

**Still open: the decision, and moving the existing files.** Unlike the
boundaries these cannot be converted and committed — users upload them, they
change, and no build step could capture them. They also cannot live in the
website's `public/`: that is immutable at runtime on Vercel, and this API has
no filesystem access to it in any case.

Three ways out, roughly in order of effort:

- **Keep the Yii host on a name of its own** (`legacy.canadianlandaccess.com`
  or similar) and point the two settings at it. Cheapest, and it keeps the old
  admin working, but it keeps the old box alive.
- **Move the photos to object storage** — Vercel Blob, S3, R2 — add the disk
  and set both values. The application needs no change.
- **Serve them from this API.** Removes the dependency rather than relocating
  it, but puts image serving on the API box.

Whichever it is, the existing files have to be copied across once. Nothing
automates that.

**App developer:** `photos` changed shape, from `string[]` to objects. That
is breaking, like `boundary_url` was, and it lands when this API deploys.
Both changes are written up together in `docs/app-api-changes.md`.

## 4. Profile images — same problem, smaller

`AccountPayload::PROFILE_COLUMNS` returns `profile_image` as a bare filename
(`1_v3_0209890.png`), served from the Yii root at `/uploads/user/`. Only 20
rows have one locally. It is the same dependency as the photos and wants the
same answer, but it has deliberately been left alone for now: the profile
payload is a flat column list, and giving one column a URL means deciding
whether the rest of that endpoint changes shape too. Worth doing in the same
pass as whatever the photos end up doing, rather than twice.

The new website does not render profile images or property photos yet, so
nothing on that side breaks — this is an app-only exposure today.

## 5. Checked and clear

- **`map_pdf`** — all 334 non-empty values are absolute `http` URLs, mostly
  `bit.ly`. No dependency on the old host. (330 of them have stray leading
  whitespace; trim before using one as an `href`.)
- **Key features** — names only, no icon files.
- **Signage barcodes** — generated codes, not files on disk.
- **`uploads/pdfs`, `uploads/fishing-pdfs`** — belong to the regulations and
  fishing add-ons, which are not built on the new site. They will need an
  answer if and when those are.
- **`config('app.url')`** — used only to label the server in the OpenAPI
  document.
- **Filesystem disks** — both point at this application's own `storage/`.

---

## Deployment checklist

Environment values that must be set rather than defaulted:

- `WEB_URL` — where the new site lives, used for `boundary_url`. Defaults to
  `https://canadianlandaccess.com`, which is right in production and wrong
  everywhere else.
- `LEGACY_WEB_URL` — must keep naming whatever serves the Yii pages, since
  confirmation and password reset still finish there.
- `PHOTOS_PATH` — the local photo disk's root. Defaults to a Windows
  development path, so it must be set wherever this deploys, unless
  `PHOTOS_DISK` names a remote disk instead.
- `PHOTOS_DISK` — which disk photos are written to. `photos` (local) today.
- `PHOTOS_URL` — where photos are read back from. Defaults to
  `LEGACY_WEB_URL`'s `/uploads/photos`. This is the one value to change on
  the day the photos move.
