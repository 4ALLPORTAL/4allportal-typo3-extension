# API Reference

The extension exposes a JSON REST API that the 4ALLPORTAL TYPO3 Connector uses to manage files in
the TYPO3 file abstraction layer (FAL).

- **Base URL**: the URL of the TYPO3 site, including the subdirectory if TYPO3 runs in one, e.g.
  `https://www.example.com/api/files`.
- **Requests**: JSON bodies need the header `Content-Type: application/json`. Only the file upload
  uses `multipart/form-data`.
- **Responses**: JSON, unless PHP or the web server rejects the request first. Timestamps are
  ISO 8601 with time zone offset, except `lastlogin`.

| Method | Route                                                | Purpose                                |
|--------|------------------------------------------------------|----------------------------------------|
| POST   | [`/api/auth`](#post-apiauth)                         | Authenticate and obtain a bearer token |
| POST   | [`/api/files`](#post-apifiles)                       | Upload a file                          |
| GET    | [`/api/files/{uid}`](#get-apifilesuid)               | Get file information                   |
| PUT    | [`/api/files/{uid}`](#put-apifilesuid)               | Update file metadata                   |
| DELETE | [`/api/files/{uid}`](#delete-apifilesuid)            | Delete a file                          |
| POST   | [`/api/files/{uid}/rename`](#post-apifilesuidrename) | Rename a file                          |
| POST   | [`/api/files/{uid}/move`](#post-apifilesuidmove)     | Move a file to another folder          |

## Authentication

Every route except `/api/auth` requires a token:

```http
Authorization: Bearer <token>
```

A token is valid for one hour. It becomes invalid earlier if the frontend user is disabled, deleted
or outside its start/end time, changes the password, or is removed from the
[allowed frontend user groups](../README.md#installation). Treat the token as an opaque string and
authenticate again on status 403.

## Errors

`/api/auth` and rejected tokens use this format:

```json
{"status": 403, "error": "Unauthorized. Please login.", "code": ""}
```

All other errors use this one:

```json
{"error": true, "message": "File not found", "statusCode": 404}
```

These errors are common to the `/api/files` routes:

| Status | Message                       | Cause                                                         |
|--------|-------------------------------|---------------------------------------------------------------|
| 400    | `uid is required`             | `{uid}` is `0`                                                |
| 403    | `Unauthorized. Please login.` | Token is missing, invalid or expired, or the user lost access |
| 404    | `File not found`              | No file with this `{uid}`                                     |
| 404    | `Endpoint not found`          | Unknown route or unsupported method                           |
| 500    | `Internal server error`       | Unexpected error, details are in the TYPO3 log                |

A 500 with a route-specific message means that FAL rejected the operation, for example because of a
denied file extension, an invalid path or missing permissions. The reason is only written to the
TYPO3 log.

## Conflict strategies

`rename` and `move` accept a `conflictStrategy` for the case that the target name is already taken.
The value is case-insensitive, unknown values are treated as `RENAME`.

| Value     | Behavior                                                 |
|-----------|----------------------------------------------------------|
| `RENAME`  | Keep both files and append a number, e.g. `photo_01.jpg` |
| `REPLACE` | Overwrite the existing file                              |
| `CANCEL`  | Leave both files unchanged and answer with status 500    |

Always continue with the `uid`, `identifier` and `name` from the response, since they can differ
from the requested values.

## Endpoints

### POST /api/auth

Authenticates a TYPO3 frontend user. Failed attempts are limited to 20 per client IP address within
5 minutes; a successful login resets the counter.

Request body:

| Field      | Type   | Required | Description                        |
|------------|--------|----------|------------------------------------|
| `username` | string | yes      | User name of the `fe_users` record |
| `password` | string | yes      | Password                           |

Response `200`:

```json
{
  "uid": 1,
  "username": "connector",
  "usergroup": [1],
  "token": "<token>",
  "first_name": "",
  "last_name": "",
  "lastlogin": 1798466669
}
```

`usergroup` contains the uids of the user's frontend groups, `lastlogin` is a Unix timestamp.

| Status | Error                                                       | Cause                                                                       |
|--------|-------------------------------------------------------------|-----------------------------------------------------------------------------|
| 403    | `Invalid credentials.`                                      | Wrong or missing credentials, inactive user or user not in an allowed group |
| 429    | `Too many authentication attempts. Please try again later.` | Rate limit exceeded                                                         |

### POST /api/files

Uploads a file. Missing folders are created. An existing file with the same name in the target
folder is replaced and keeps its `uid`.

Request body (`multipart/form-data`):

| Field        | Type    | Required | Default            | Description                                                         |
|--------------|---------|----------|--------------------|---------------------------------------------------------------------|
| `file`       | file    | yes      |                    | File content. The field name is not checked, the first file is used |
| `targetPath` | string  | yes      |                    | Folder path relative to the storage root, `/` for the root folder   |
| `fileName`   | string  | no       | uploaded file name | Name of the stored file                                             |
| `storageUid` | integer | no       | `1`                | Uid of the FAL storage                                              |

```bash
curl -X POST https://www.example.com/api/files \
  -H "Authorization: Bearer $TOKEN" \
  -F "file=@photo.jpg" -F "targetPath=4allportal/products"
```

Response `200`: a [file object](#file-object).

| Status | Message                              | Cause                                                                                         |
|--------|--------------------------------------|-----------------------------------------------------------------------------------------------|
| 400    | `No file uploaded`                   | No file in the request, or the file exceeds PHP's `upload_max_filesize`                       |
| 400    | `targetPath is required`             | `targetPath` is missing or empty                                                              |
| 400    | `Invalid storageUid: <uid>`          | `storageUid` is not a positive number                                                         |
| 400    | `Storage not found: <uid>`           | No storage with this uid                                                                      |
| 400    | `Upload failed with error code: <n>` | PHP reported an [upload error](https://www.php.net/manual/en/features.file-upload.errors.php) |
| 400    | `Uploaded file is empty`             | The file has 0 bytes. An existing file with the same name is not changed                      |
| 409    | `File already exists`                | FAL reported a name conflict despite replacing                                                |
| 500    | `Upload failed`                      | FAL rejected the file, see [Errors](#errors)                                                  |

If the whole request exceeds PHP's `post_max_size` or a limit of the web server, the response
depends on the server setup, for example status 413 without a JSON body or `No file uploaded`.

### GET /api/files/{uid}

Returns information about a file, not its content.

Response `200`: a [file object](#file-object).

| Status | Message                   | Cause                            |
|--------|---------------------------|----------------------------------|
| 500    | `Failed to retrieve file` | FAL error, see [Errors](#errors) |

### PUT /api/files/{uid}

Updates the metadata of a file. Only the fields in the request are changed: an empty string clears a
field, `null` and unknown fields are ignored.

Request body, at least one field:

| Field         | Type   | Description      |
|---------------|--------|------------------|
| `title`       | string | Title            |
| `description` | string | Description      |
| `alternative` | string | Alternative text |
| `keywords`    | string | Keywords         |
| `copyright`   | string | Copyright notice |

Response `200`:

```json
{"success": true, "message": "Metadata updated successfully"}
```

| Status | Message                     | Cause                            |
|--------|-----------------------------|----------------------------------|
| 400    | `No metadata provided`      | Body is empty or not valid JSON  |
| 500    | `Failed to update metadata` | FAL error, see [Errors](#errors) |

### DELETE /api/files/{uid}

Deletes a file. Parent folders that are empty afterwards are deleted as well.

Response `200`:

```json
{"success": true, "message": "File deleted successfully"}
```

| Status | Message                 | Cause                            |
|--------|-------------------------|----------------------------------|
| 500    | `Failed to delete file` | FAL error, see [Errors](#errors) |

### POST /api/files/{uid}/rename

Renames a file within its folder.

Request body:

| Field              | Type   | Required | Default  | Description                                             |
|--------------------|--------|----------|----------|---------------------------------------------------------|
| `newFileName`      | string | yes      |          | New name. Without an extension, the current one is kept |
| `conflictStrategy` | string | no       | `RENAME` | See [Conflict strategies](#conflict-strategies)         |

Response `200`:

```json
{
  "uid": 1,
  "identifier": "/4allportal/products/new-name.jpg",
  "name": "new-name.jpg",
  "previousName": "photo.jpg",
  "modifiedAt": "2026-01-15T10:30:00+00:00"
}
```

If `REPLACE` overwrites an existing file, the renamed file takes over the `uid` of the overwritten
file, which is the one in the response. The file no longer exists under its previous name. Discard
its previous `uid`: `GET` still answers 200 for it, although the file is gone.

| Status | Message                   | Cause                                                            |
|--------|---------------------------|------------------------------------------------------------------|
| 400    | `newFileName is required` | `newFileName` is missing or empty                                |
| 500    | `Failed to rename file`   | Name conflict with `CANCEL`, or FAL error, see [Errors](#errors) |

### POST /api/files/{uid}/move

Moves a file to another folder of the same storage and optionally renames it. Missing folders are
created, previous parent folders that are empty afterwards are deleted.

> [!WARNING]
> By default, an existing file with the same name in the target folder is overwritten. The moved
> file keeps its `uid`, but the `uid` of the overwritten file stays valid and points to the same
> path. Discard it and do not call any route with it: `DELETE` with that `uid` deletes the moved
> file.

Request body:

| Field              | Type   | Required | Default      | Description                                                       |
|--------------------|--------|----------|--------------|-------------------------------------------------------------------|
| `targetPath`       | string | yes      |              | Folder path relative to the storage root, `/` for the root folder |
| `newFileName`      | string | no       | current name | New file name                                                     |
| `conflictStrategy` | string | no       | `REPLACE`    | See [Conflict strategies](#conflict-strategies)                   |

Response `200`:

```json
{
  "uid": 1,
  "identifier": "/4allportal/archive/photo.jpg",
  "name": "photo.jpg",
  "previousPath": "/4allportal/products/photo.jpg",
  "modifiedAt": "2026-01-15T10:30:00+00:00"
}
```

| Status | Message                  | Cause                                                            |
|--------|--------------------------|------------------------------------------------------------------|
| 400    | `targetPath is required` | `targetPath` is missing or empty                                 |
| 500    | `Failed to move file`    | Name conflict with `CANCEL`, or FAL error, see [Errors](#errors) |

## File object

```json
{
  "uid": 1,
  "identifier": "/4allportal/products/photo.jpg",
  "name": "photo.jpg",
  "size": 204800,
  "mimeType": "image/jpeg",
  "extension": "jpg",
  "storageUid": 1,
  "createdAt": "2026-01-15T10:30:00+00:00",
  "modifiedAt": "2026-01-15T10:30:00+00:00"
}
```

| Field        | Type    | Description                             |
|--------------|---------|-----------------------------------------|
| `uid`        | integer | Uid of the FAL file, used in all routes |
| `identifier` | string  | Path relative to the storage root       |
| `name`       | string  | File name                               |
| `size`       | integer | Size in bytes                           |
| `mimeType`   | string  | MIME type                               |
| `extension`  | string  | File extension                          |
| `storageUid` | integer | Uid of the FAL storage                  |
| `createdAt`  | string  | Creation time                           |
| `modifiedAt` | string  | Last modification time                  |
