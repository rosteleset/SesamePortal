# Sesame DVR: Product Description

[Русская версия](SESAME-DVR-PRODUCT-DESCRIPTION.ru.md)

Sesame DVR is a server-side video recording and viewing system for IP cameras.
The product is installed on a Linux server, connects to cameras and other video
sources over RTSP/HTTP URLs and UDP multicast, accepts push delivery over
RTMP, SRT and RTSP, maintains a video archive, serves live video, and provides a web
interface for stream management, archive playback, and system diagnostics.

Sesame DVR can be used as a lightweight DVR/NVR server at sites that require
centralized video ingest, recording, fast time-based search, and access to live
or archived video through a browser, API, or embedded player.

## Use Cases

- recording video from IP cameras, RTSP/HTTP sources, UDP multicast, and push
  streams;
- SRT/MPEG-TS delivery from an Edge Agent or external publisher to Sesame DVR;
- ingesting HLS and UDP multicast without unnecessary transcoding, as well as
  looped local video files and static images for live publishing;
- remote live video viewing through a browser;
- archive playback on a timeline;
- accelerated review of long periods using the timelapse archive;
- exporting a selected archive fragment as MP4;
- storing and playing encrypted archives, including end-to-end encryption at
  the Edge Agent;
- publishing cameras and archives to customers, operators, or external systems;
- embedding the video player into third-party web applications;
- monitoring cameras, ingest processes, the server, and connected clients;
- exposing OpenMetrics/Prometheus metrics for external monitoring and alerting;
- collecting ONVIF motion events and correlating motion with the video archive;
- retaining only archive intervals protected by events;
- recording to a single disk, multiple disks or S3.
- DVR server redundancy with automatic backup recording and recovery of missing
  archive intervals;
- centralized management of large camera deployments within license and server
  capacity limits.

## Core Features

### Camera Ingest and Recording

Sesame DVR accepts video from IP cameras and other sources over RTSP or a
compatible HTTP URL, local UDP multicast/MPEG-TS, and push delivery over
RTMP/FLV, SRT/MPEG-TS or RTSP. It supports direct ingest, HLS and UDP multicast
passthrough, uploaded looped video files, and static JPEG sources.

Each stream can configure its source, TCP/UDP transport for RTSP, archive and
retention settings, audio mode (`copy`, disabled, or AAC transcoding), WebRTC,
playback authorization, and additional ingest options. An ordered list of
fallback sources can also be configured. Sesame DVR automatically switches to
the next URL when input or video disappears from the active source.

For UDP multicast sources, set `sourceType=udp_multicast` and use a source such
as `udp://@239.10.10.10:5000?localaddr=192.168.0.1...` to explicitly select the
network interface used to join the multicast group.

For sites behind NAT or on unstable networks, Sesame DVR Edge Agent can read a
local camera over RTSP/ONVIF and deliver the stream to the central DVR over
SRT/MPEG-TS. Sesame DVR handles these cameras as regular `sourceType=push`
streams, records them, and provides live and archive playback through HLS,
WebRTC, and the embedded player. SRT uses one shared UDP port and routes streams
by `streamid=sesame:stream=<streamName>`, so a separate public port is not
required for every camera.

Compatible direct-ingest streams can simultaneously publish an additional
MPEG-TS UDP multicast output. If the relay fails, archive recording and live
playback over HLS and WebRTC continue.

SesameDVR starts enabled cameras automatically, monitors incoming video,
and can restart a stream if recording stops advancing.

For multicast MPEG-TS, use `udp://` for raw TS or `rtp://` for RTP packets.
Use `hls_passthrough` for HLS with MPEG-TS segments. For fMP4 segments, select
`direct` and enter the HTTP(S) URL of the playlist.

Streams and templates support H.264 or HEVC transcoding with codec profile and
level, scaling, deinterlacing, output frame rate and CBR or VBR rate control.
AAC output supports 8, 16, 24 and 48 kHz.

Dahua cameras and recorders with Auto Register connect to the DVR by Device ID.
The NetSDK gateway on Linux x86-64 requires the `vendor-agent` feature and
supports the main stream of a camera or a [selected recorder channel](sesame-dvr-api.en.md#dahua-auto-register).

See the [list of compatible cameras and video recorders](https://rosteleset.github.io/SesamePortal/user-manual/en/#cameras).

### Live Viewing

Browser playback options include:

- live HLS streams;
- native WebRTC/WHEP for H.264 and browser-supported HEVC;
- optional G.711 audio passthrough for compatible streams;
- a multi-bitrate HLS master playlist for preconfigured variants of one stream;
- HLS fallback when WebRTC is unavailable for a particular stream or browser.

This allows Sesame DVR to serve as a live video source for an operator console,
customer portal, or standalone camera page.

WebRTC can be enabled or disabled independently for each stream. With
recording disabled, DVR keeps a short live buffer on disk or in memory.
Direct and UDP multicast sources can also start on demand. DVR starts
receiving video when an HLS, LL-HLS or WebRTC viewer connects and stops
one minute after the last viewer leaves.

Each stream has separate controls for HLS, LL-HLS, WebRTC, MP4, JPEG, the
embedded player and the playback API. RTSP output has its own settings.
VLC and set-top boxes can receive continuous MPEG-TS over HTTP at
`/<stream>/mpegts` for multicast passthrough and streams with video transcoding or AAC encoding.
This requires HLS to be enabled and the video to be unencrypted.

Administrators can set the Auth Backend URL per stream, template or server.
The DVR can check tokens for HLS segments and recheck permissions for WebRTC
and RTSP viewers whose access is tied to a session.

### Video Archive

Sesame DVR writes a durable DVR archive to disk as self-contained fMP4 segments
and indexes them for fast access to a requested time range. The archive can be
played through a time-bounded HLS playlist, opened in the web interface, or
used by third-party applications through HTTP endpoints.

For cameras with ONVIF events, the embedded player can play archive video in a
motion-only mode. Intervals without motion events are skipped while the
timeline remains tied to the actual archive time.

[Event retention](https://rosteleset.github.io/SesamePortal/user-manual/en/#events) keeps motion clips beyond the
continuous recording period. For example, 14 days of continuous recording and
7 extra days keep motion clips for up to 21 days. Set a storage quota and
choose how much video to include before and after each event.

[Timelapse](https://rosteleset.github.io/SesamePortal/user-manual/en/#timelapse) speeds up review of long periods.
The timeline shows when each frame was captured.

Each camera can have its own retention period within licence limits. MP4 and
JPEG previews expire with the recordings they represent. For streams without
archive recording, the latest previews replace the previous ones.

### Storage and Scaling

When [choosing a server](https://rosteleset.github.io/SesamePortal/user-manual/en/#sizing),
we recommend one server-grade NVMe SSD for the operating system, SesameDVR,
camera indexes, events and volume metadata. A separate SSD for metadata is
optional. The default directory applies to new cameras and volumes. You can
move existing camera metadata while recording continues.

[Estimate archive capacity](https://rosteleset.github.io/SesamePortal/user-manual/en/#capacity)
and allow space for previews. We recommend using each HDD as a separate
volume without RAID.

Use `SingleVolume` for a single disk or `MultiVolume` to spread recordings
across several disks. Assign a specific volume to a stream or select a
round-robin, weighted round-robin or least-used policy. If a volume goes
offline, recordings on the remaining disks stay accessible.

[Grouping segments](https://rosteleset.github.io/SesamePortal/user-manual/en/#archive-packs) reduces file count
on disk or the number of objects in a bucket when using local buffering.
The target duration is 1–60 minutes per file. Each completed segment is
available immediately. HLS and LL-HLS URLs stay the same.

[S3 recording](https://rosteleset.github.io/SesamePortal/user-manual/en/#s3-archive) supports
direct uploads and local buffering. A local buffer can absorb an outage
until it fills up. Direct recording leaves no local video copy to recover
a lost segment. Back up the local indexes and any encryption keys.

### Archive Export

The player exports up to one hour of regular recordings as one MP4 and
splits longer intervals at clock-hour boundaries. Users can download
individual parts or all files. Allow extra time around an important event
and check the downloaded copy. Recording gaps may shorten an export.
The DVR logs how many missing or damaged segments it had to skip.

The [API](sesame-dvr-api.en.md#flussonic-api) can save an archive clip as
an MP4 on a configured S3 volume without sending S3 credentials in the request.

With compatible versions of SesamePortal and SesameDVR, administrators can
enable watermarking per camera. When Portal authorizes the export, the DVR
embeds the viewer's login in the downloaded archive or timelapse MP4.
Administrators can [exempt individual users from MP4 watermarking](https://rosteleset.github.io/SesamePortal/user-manual/en/#watermark-exemption)
while keeping the login visible in the player and on video walls.
Watermarking requires a single H.264 or HEVC video track. The original
recording stays unchanged.

### Encrypted Streams

With the `encryption` license feature, Sesame DVR can store Live HLS and archive
video as SAMPLE-AES/CBCS `1:9`. The owner's key pair is generated in the browser:
the server stores only the public key, while the private key is offered to the
user as a download and is never stored in Sesame DVR. If all applicable private
keys are lost, an administrator password cannot restore access to the footage.

With server-side encryption, administrators can add multiple recipients and
grant access to older footage separately. A recipient can retain access to
older footage after being removed from the list for new recordings.

Two recording modes are supported:

- Sesame DVR receives a clear stream, generates content encryption keys on a
  configurable rotation schedule, and encrypts H.264/H.265 CMAF before storage;
- a trusted Edge Agent next to the camera receives RTSP, packages and encrypts
  CMAF without transcoding, and sends it over SRT together with key identifiers
  and wrapped keys. While receiving, recording, and storing such a passthrough
  stream, Sesame DVR never receives clear video, clear content keys, or the
  owner's private key.

Compatible Chromium browsers can decrypt HLS locally using ClearKey/EME.
For server-side HLS decryption, the player asks for consent to send the
necessary content encryption keys (CEKs) to the DVR temporarily. Desktop
Firefox and Safari can use this mode.

Exporting an encrypted recording as an ordinary MP4 requires the DVR to allow
temporary CEK transfer. This is disabled by default. Starting a download
triggers the transfer without a separate consent dialog. The recipient's
private key stays in the browser. The downloaded file plays without it.
[Viewing and exporting encrypted footage](https://rosteleset.github.io/SesamePortal/user-manual/en/#encrypted-playback).

WebRTC can be disabled per stream. Compatible SesameAgent SRT streams in
`passthrough_cbcs` mode support end-to-end encrypted WebRTC live video.
This mode is video-only and requires a recipient key and a browser with
WebRTC Encoded Transform support.

The DVR removes unused content key records as the associated archive expires.

### Redundancy and Archive Recovery

With the `dvr_failover` feature, two Sesame DVR servers can be linked as Master
and Backup. The Backup monitors Master freshness and starts recording after a
sustained failure. An optional short hot buffer can preserve several minutes
before the failure is detected.

After recovery, the Master can download missing segments from the Backup, verify
the ranges already present, and acknowledge a successful transfer. The Backup
removes acknowledged data after a grace period and applies its own age and byte
limits. The API also exposes health, manual start and stop, repair, and dry-run
stream placement planning across nodes.

### Administrator Web Interface

The built-in admin panel allows the system to be managed without editing
configuration files manually. The UI can be used to:

- add, edit, start, stop, enable, and disable streams;
- inspect the state of all cameras and their archives;
- see which streams are recording, running, stopped, or reporting errors;
- open live and archive playback;
- inspect the selected stream log and the global runtime log;
- run ffprobe diagnostics for a camera;
- configure RTSP transport, fallback sources, audio, WebRTC, timelapse, event
  retention, archive volume, and stream encryption;
- manage playback authorization;
- inspect active playback client users, active WebRTC clients, and recent HLS
  clients;
- work with ONVIF devices and motion events;
- manage storage volumes and run catalog audits and rebuilds;
- view the server health dashboard.

The initial credentials are `admin / admin`; the interface requires the
administrator to change this temporary password after the first sign-in.

### ONVIF and Motion Events

Sesame DVR can discover ONVIF devices from RTSP sources, test device
availability, store the ONVIF camera list, and collect PullPoint events. An
ONVIF device can be added from a selected RTSP stream: the system attempts to
find an endpoint for that camera and asks for confirmation before writing it to
the configuration.

When the camera address changes, you can update the ONVIF address at the same
time. Before saving, the DVR lists other streams that receive events from
that device.

The DVR stores events separately from video. The player timeline shows recordings
and motion events together, including motion still in progress.

### Embedded Player and API

Each camera has an embedded player that can be integrated into a third-party
interface. It supports live video, a DVR timeline, seeking to archive time,
motion-only archive playback, timelapse, MP4 range selection and export,
current-frame capture, mouse/touch zoom, and private-key input for encrypted
streams.

HTTP endpoints are also available for live HLS, archive HLS playlists, MP4
export, previews, recording status, WebRTC/WHEP, and the management API. This
allows Sesame DVR to integrate with customer portals, internal monitoring
systems, billing platforms, CRM systems, and industry-specific applications.

### Monitoring and Diagnostics

The overview compares actual and expected numbers of streams receiving video
and recording. Alerts link to the affected streams or volumes. Administrators
can track frame rate and lag per transcoded stream. GPU, NVENC and NVDEC
utilization figures are also available while NVENC is encoding video.

The dashboard displays the current server state and metric history. It includes
CPU, memory, disk, network, ingest load, stream status, process, client session,
and log information.

External monitoring systems can scrape the `/metrics` endpoint in OpenMetrics
format. Endpoint authorization is configured independently from the admin UI
and playback tokens and supports `disabled`, `none`, `bearer`, and `basic`
modes. This makes it possible to connect Prometheus, Grafana, and alert rules
without giving the monitoring system a management token.

On-demand diagnostics show disk load, the size of the deletion queue,
and the delay in updating archive indexes.

This information helps an administrator quickly determine whether a problem is
caused by a camera, network access, disk, CPU, ffmpeg/ingest, or overall server
load.

### Public Access

The installer can configure nginx to provide HTTP or HTTPS access to the web
interface, API, and archive. With this setup, the DVR listens on
`127.0.0.1:3000`. Port `3000` does not need to be open to external clients.

When a domain is provided, the installer can issue a Let's Encrypt certificate
through ACME and enable HTTPS. If the server already has a custom nginx
configuration, the installer does not overwrite unrelated sites unless an
explicit Sesame DVR domain is provided.

### Licensing and Updates

The `sesame-dvr-reload` command reads the JSON configuration again, restarts
affected streams and reports settings that require a service restart. Before
a full update, the DVR checks RTMP module compatibility with the installed
nginx version. After support confirms a license rebind, administrators can
restore service from the panel.

A protected installation is activated with a license key through the license
server. The license is bound to the server and defines limits such as the number
of cameras, expiration date, maximum retention, and maximum number of active
playback client users. A playback client user is identified by the combination
of the client IP address and `User-Agent`. The limit covers HLS, WebRTC and
MPEG-TS over HTTP.
Additional capabilities, including encrypted archives and DVR failover, are
enabled by separate license features.

Use the standard command to update an installed system:

```bash
sudo sesame-dvr-update
```

The updater downloads a ready-to-install release. When a compatible fix is
available, the panel offers an update without a restart. Schedule a full
update for a time when a brief recording interruption is acceptable.

## Typical Workflow

1. The administrator prepares a Linux server and domain.
2. The administrator runs the installation command with a license key.
3. The installer sets up dependencies, the service, nginx publishing, and
   license activation.
4. The administrator opens the admin UI, changes the password, and adds cameras.
5. Sesame DVR starts recording and serving live video.
6. Operators or external systems use the web interface, embedded player, or API
   for live viewing, archive playback, and MP4 export.

## Where Sesame DVR Is Most Useful

- sites with IP cameras that require a centralized video archive;
- integrators who need to deploy a DVR server quickly at a customer site;
- customer portals where video must be available in a browser;
- monitoring systems for buildings, construction sites, warehouses, offices,
  factories, and remote locations;
- projects that need HTTP/API access to live and archived video without a
  heavyweight VMS platform;
- installations that require controlled archive retention with automatic
  cleanup of old recordings.

## Operating Model

Sesame DVR runs as a `systemd` service. Its main data is stored in the file
system:

- configuration and license state in `/var/lib/sesame-dvr`;
- the default video archive in `/var/dvr/segments`;
- additional archive volumes under the roots configured for storage volumes;
- previews on disk, in S3, or in memory depending on the configuration.
- ONVIF events in `/var/dvr/onvif-events` or the configured metadata directory;
- the application in `/opt/sesame-dvr/current`.

The archive does not require a separate database.

## Important Limitations

Sesame DVR is not a general-purpose video analytics system. It does not perform
face, license plate, object, or behavioral recognition without external
integrations.

WebRTC passes video to each viewer without an extra encoding step. The browser
must support the stream's video codec. The DVR can convert AAC or mono RTP L16
at 8 kHz to G.711 when a viewer connects. HLS is available as a fallback.

Encrypted H.265 support depends on the media capabilities of the browser and
operating system. Chromium uses ClearKey/EME, while Safari requires an explicitly
confirmed temporary server-decryption mode. Sesame DVR has no recovery copy of
the owner's private key.

Performance and maximum camera count depend on CPU, storage, network, camera
codec profiles, bitrate, archive retention, and the features enabled for the
installation.
