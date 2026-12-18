# CLAS API: two breaking changes for the mobile app

December 2026. Please read before the next app release.

Two fields on the listing endpoints have changed shape. Both are breaking,
and both land **when the API deploys**, not at the website cutover — so the
app update needs to be ready before that deploy. Nothing else in the API is
affected.

Affected endpoints, all of which share one payload builder:

- `GET /v1/listings/detail`
- `GET /v1/listings/public-detail`
- `POST /v1/listings/subscribe`
- `POST /v1/listings/unsubscribe`
- `POST /v1/manage-listings/upload-photos` and the managed listing detail
  (photos only)

---

## 1. `kml_url` is gone. Read `boundary_url`

```diff
- "kml_url":      "https://canadianlandaccess.com/uploads/kml/ALEXANDER_134.kml"
+ "boundary_url": "https://canadianlandaccess.com/map/fn/ALEXANDER_134.geojson"
```

It is **GeoJSON, not KML**, and it covers more than `kml_url` did: First
Nations boundaries as before, and Alberta grazing lands, which had no field
at all previously.

Four things that will catch you out:

1. **It can be `null`** — most listings have no published boundary.
2. **A non-null URL can still 404.** Only a handful of grazing listings
   actually have a file and nothing in the data records which. Treat a 404 as
   "no boundary", not as an error worth showing.
3. **The two sources need different drawing.** First Nations boundaries are a
   `MultiLineString` — draw them as lines, not a filled shape. (The original
   KML set `<fill>0</fill>`, which is why they look like outlines on the old
   site.) Alberta grazing lands are a `GeometryCollection` of polygons and
   can be filled.
4. **The body is a bare geometry object**, not a `Feature` or a
   `FeatureCollection`. If your GeoJSON library expects a Feature, wrap it:
   `{"type": "Feature", "geometry": <body>, "properties": {}}`.

You no longer need `kml_file_exists` to decide whether to fetch. It is still
returned and still accurate, but `boundary_url` being non-null says the same
thing more directly.

**Why this changed.** The KML files are served out of the old website's
document root. At the cutover that hostname starts serving a new site, which
does not have them — so every `kml_url` would have stopped resolving on that
day, silently: no error, just properties with no boundary. The files have
been converted ahead of time and are served from a location that survives the
cutover.

**Worth knowing:** the converted files are dramatically smaller. The largest
boundary went from 18.7 MB of KML to 421 KB gzipped, and the median is around
1 KB. If you previously avoided fetching these on a mobile connection, that
calculation has changed. They are simplified to roughly 2 m, which is fine for
display but not survey-grade — please don't use them to settle where a fence
is.

---

## 2. `photos` is now a list of objects, not file names

```diff
- "photos": ["7b1c....jpg"]
+ "photos": [
+   {
+     "name":          "7b1c....jpg",
+     "thumbnail_url": ".../uploads/photos/8202/list_7b1c....jpg",
+     "url":           ".../uploads/photos/8202/detail_7b1c....jpg",
+     "original_url":  ".../uploads/photos/8202/7b1c....jpg"
+   }
+ ]
```

- `thumbnail_url` — the 400x200 size, for a gallery strip
- `url` — the 800x400 size, for a full-screen view
- `original_url` — the upload as it came in

The managed-listing photo rows (from `upload-photos`, and the managed listing
detail) gained the same three fields. `photo_name` on those rows is
**unchanged** — `delete-photos` still identifies a photo by name, so keep
using it there.

**Please stop building photo paths.** The app currently assembles
`/uploads/photos/<land_id>/list_<name>` itself. Where those files are hosted
is still being decided, and the entire point of returning URLs is that when
they move, the app needs no release. If you hardcode the pattern again, the
move breaks the app a second time.

---

## What to do

1. Replace `kml_url` with `boundary_url`, and parse the response as GeoJSON.
2. Draw First Nations boundaries as lines, grazing lands as filled polygons.
3. Handle `null` and 404 as "no boundary", quietly.
4. Read `photos[].thumbnail_url` and `photos[].url` instead of composing
   paths from `photos[]` strings.
5. Keep using `photo_name` for `delete-photos`.

## What has not changed

Authentication, every other field on these endpoints, and every other
endpoint. `kml_file_exists`, `kml_data`, `map_pdf` and `profile_image` are all
untouched. (`profile_image` is still a bare file name; it will likely get the
same treatment as photos later, and you will get the same kind of note.)

## Reference

The OpenAPI document describes all of this, including the schemas:
`GET /docs/openapi.json` on the API, with the browsable version at `/docs`.

Please send questions back rather than guessing at the shapes — particularly
on the `MultiLineString` vs polygon distinction, which is the one most likely
to produce a map that looks nearly right.
