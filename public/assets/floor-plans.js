(() => {
  "use strict";
  const upload = document.querySelector('input[type="file"][name="image"][data-max-bytes]');
  upload?.addEventListener("change", () => {
    upload.setCustomValidity(upload.files[0]?.size > Number(upload.dataset.maxBytes) ? upload.dataset.limitMessage : "");
  });
  if (!window.L) return;
  const plans = JSON.parse(document.getElementById("fp-data")?.textContent || "[]");
  const ns = "http://www.w3.org/2000/svg";
  const imageUrl = plan => "/viewer/map/plan-image?id=" + encodeURIComponent(plan.id);
  const number = input => input?.value.trim() ? Number(input.value) : NaN;

  // Use the same image-space pyramid on the rotated geographic map and in both plan editors.
  const TileOverlay = L.Layer.extend({
    initialize(plan, latLngAt, opacity) {
      this.plan = plan;
      this.latLngAt = latLngAt;
      this.opacity = opacity;
      this.images = new Map();
    },
    getEvents() {
      return {move:this.schedule, resize:this.schedule, zoomend:this.draw, viewreset:this.draw};
    },
    onAdd(map) {
      this.container = L.DomUtil.create("div", "fp-tiles fp-overlay leaflet-zoom-hide", map.getPane("overlayPane"));
      this.container.style.opacity = this.opacity;
      this.draw();
    },
    onRemove() {
      cancelAnimationFrame(this.frame);
      this.frame = null;
      this.container.remove();
      this.images.clear();
    },
    schedule() {
      if (this.frame == null) this.frame = requestAnimationFrame(() => { this.frame = null; this.draw(); });
    },
    draw() {
      const map = this._map;
      if (!map || !this.container) return;
      const {width,height,id} = this.plan;
      const project = (x,y) => map.project(this.latLngAt(x,y)).subtract(map.getPixelOrigin());
      const origin = project(0,0);
      const across = project(width,0).subtract(origin).divideBy(width);
      const down = project(0,height).subtract(origin).divideBy(height);
      const det = across.x * down.y - across.y * down.x;
      if (!det) return;
      const viewport = L.bounds(map.containerPointToLayerPoint([0,0]), map.containerPointToLayerPoint(map.getSize()));
      const corners = [viewport.min, viewport.max, viewport.getTopRight(), viewport.getBottomLeft()];
      const area = L.bounds(corners.map(p => {
        const d = p.subtract(origin);
        return L.point((d.x * down.y - d.y * down.x) / det, (across.x * d.y - across.y * d.x) / det);
      }));
      const max = Math.ceil(Math.log2(Math.max(width,height)));
      const preview = Math.min(max, 8);
      const density = Math.hypot(across.x,across.y) * Math.min(window.devicePixelRatio || 1, 2);
      const level = Math.max(preview, Math.min(max, max + Math.ceil(Math.log2(density))));
      const keep = new Set();
      const paint = (z, x, y) => {
        const step = 2 ** (max-z), span = 512 * step;
        const w = Math.min(span,width-x*span), h = Math.min(span,height-y*span);
        const p = origin.add(across.multiplyBy(x*span)).add(down.multiplyBy(y*span));
        if (z !== preview) {
          const right = p.add(across.multiplyBy(w)), bottom = p.add(down.multiplyBy(h));
          if (!viewport.intersects(L.bounds([p,right,bottom,right.add(down.multiplyBy(h))]))) return;
        }
        const key = [z,x,y].join("/");
        keep.add(key);
        let img = this.images.get(key);
        if (!img) {
          img = document.createElement("img");
          img.alt = "";
          img.decoding = "async";
          img.width = Math.ceil(w/step);
          img.height = Math.ceil(h/step);
          img.src = "/viewer/map/plan-tile?id=" + encodeURIComponent(id) + "&level=" + z + "&x=" + x + "&y=" + y;
          this.images.set(key,img);
          this.container.append(img);
        }
        // Edge tiles can end on a fractional source pixel at reduced resolutions.
        const sx = w/img.width, sy = h/img.height;
        img.style.transform = "matrix(" + [across.x*sx,across.y*sx,down.x*sy,down.y*sy,p.x,p.y].join(",") + ")";
      };
      if (area.intersects(L.bounds([0,0],[width,height]))) {
        // A small overview stays underneath while the visible detail tiles arrive.
        if (level === preview || this.plan.mime === "image/jpeg") paint(preview,0,0);
        if (level > preview) {
          const span = 512 * 2 ** (max-level);
          const endX = Math.min(Math.ceil(width/span)-1, Math.floor(area.max.x/span));
          const endY = Math.min(Math.ceil(height/span)-1, Math.floor(area.max.y/span));
          for (let y=Math.max(0,Math.floor(area.min.y/span)); y<=endY; y++) {
            for (let x=Math.max(0,Math.floor(area.min.x/span)); x<=endX; x++) paint(level,x,y);
          }
        }
      }
      for (const [key,img] of this.images) {
        if (!keep.has(key)) { img.remove(); this.images.delete(key); }
      }
    }
  });

  // Project once at a fixed Web Mercator zoom. Every map zoom uses the same alignment.
  function geometry(plan, anchors) {
    if (!anchors || anchors.some(p => !Object.values(p).every(Number.isFinite))) return null;
    const [a, b] = anchors;
    if (anchors.some(p => Math.abs(p.lat) > 85.051128 || Math.abs(p.lng) > 180)) return null;
    const project = (lat, lng) => L.CRS.EPSG3857.latLngToPoint(L.latLng(lat, lng), 20);
    const unproject = xy => L.CRS.EPSG3857.pointToLatLng(xy, 20);
    const near = lng => a.lng + ((lng - a.lng + 540) % 360 - 180);
    const origin = project(a.lat, a.lng);
    const delta = project(b.lat, near(b.lng)).subtract(origin);
    const dx = b.x - a.x, dy = b.y - a.y;
    const len = dx * dx + dy * dy;
    if (len < 1 || delta.distanceTo([0, 0]) < 0.001) return null;
    const u = (delta.x * dx + delta.y * dy) / len;
    const v = (delta.y * dx - delta.x * dy) / len;
    const pixel = (x, y) => origin.add([u * (x-a.x) - v * (y-a.y), v * (x-a.x) + u * (y-a.y)]);
    const bounds = L.bounds([pixel(0,0), pixel(plan.width,0), pixel(0,plan.height), pixel(plan.width,plan.height)]);
    const geoBounds = L.latLngBounds(unproject(bounds.min), unproject(bounds.max));
    const offset = pixel(0,0).subtract(bounds.min);
    return {
      bounds: geoBounds,
      rotationDeg: Math.atan2(v, u) * 180 / Math.PI,
      // Inverse mapping is only for drawing saved geographic positions on the image.
      onImage(lat, lng) {
        const d = project(lat, near(lng)).subtract(origin);
        const scale = u*u + v*v;
        return {x:a.x + (u*d.x + v*d.y)/scale, y:a.y + (u*d.y - v*d.x)/scale};
      },
      overlay(opacity) {
        if (plan.tiled) return new TileOverlay(plan, (x,y) => unproject(pixel(x,y)), opacity);
        const svg = document.createElementNS(ns, "svg");
        const size = bounds.getSize();
        svg.setAttribute("viewBox", [0,0,size.x,size.y].join(" "));
        svg.setAttribute("preserveAspectRatio", "none");
        const image = document.createElementNS(ns, "image");
        image.setAttribute("width", plan.width);
        image.setAttribute("height", plan.height);
        image.setAttribute("href", imageUrl(plan));
        image.setAttribute("transform", "matrix(" + [u,v,-v,u,offset.x,offset.y].join(" ") + ")");
        svg.append(image);
        return L.svgOverlay(svg, geoBounds, {interactive:false, opacity, className:"fp-overlay"});
      }
    };
  }

  function showOnMap(map, cameraLayer, planMarkers) {
    const select = document.getElementById("fp-focus");
    if (!select) return;
    const counts = new Map();
    for (const {id} of planMarkers) counts.set(id, (counts.get(id) || 0) + 1);
    const layers = plans.flatMap(plan => {
      const geo = geometry(plan, plan.anchors);
      if (!geo) return [];
      const bounds = geo.bounds;
      const size = map.project(bounds.getNorthEast(), 20).subtract(map.project(bounds.getSouthWest(), 20));
      const count = counts.get(plan.id) || 0;
      const detailWidth = Math.min(480, Math.max(200, 60 * Math.sqrt(count)));
      const detailZoom = Math.min(map.getMaxZoom(), 20 + Math.ceil(Math.log2(detailWidth / Math.max(size.x, -size.y))));
      const overview = count > 1 ? L.marker(bounds.getCenter(), {
        title: plan.name + " · " + count,
        icon: L.divIcon({className:"fp-count fp-overview", html:String(count), iconSize:[32,32], iconAnchor:[16,16]})
      }) : null;
      overview?.on("click", () => {
        select.value = plan.id;
        focusPlan({plan,geo,detailZoom});
      });
      return [{plan, geo, detailZoom, overview, layer:null}];
    });
    function focusPlan({plan,geo,detailZoom}) {
      const fit = map.getBoundsZoom(geo.bounds, false, [32,32]);
      map.setView(geo.bounds.getCenter(), Math.min(map.getMaxZoom(), Math.max(plan.min_zoom, detailZoom, fit)), {animate:false});
      update();
    }
    function update() {
      const visible = [];
      const hidden = new Set();
      const sorted = layers.slice().sort((a,b) => Number(b.plan.id === select.value) - Number(a.plan.id === select.value));
      for (const entry of sorted) {
        const inView = map.getZoom() >= entry.plan.min_zoom && map.getBounds().intersects(entry.geo.bounds);
        const overlap = inView && visible.some(item => item.geo.bounds.overlaps(entry.geo.bounds));
        const summarized = inView && !overlap && entry.overview && map.getZoom() < entry.detailZoom;
        if (summarized) {
          if (!map.hasLayer(entry.overview)) entry.overview.addTo(map);
          hidden.add(entry.plan.id);
        } else if (entry.overview && map.hasLayer(entry.overview)) {
          map.removeLayer(entry.overview);
        }
        if (inView && !overlap) {
          visible.push(entry);
          entry.layer ||= entry.geo.overlay(1);
          if (!map.hasLayer(entry.layer)) entry.layer.addTo(map);
        } else {
          if (entry.layer && map.hasLayer(entry.layer)) map.removeLayer(entry.layer);
          if (overlap) hidden.add(entry.plan.id);
        }
      }
      for (const {id,marker} of planMarkers) {
        if (hidden.has(id) && cameraLayer.hasLayer(marker)) cameraLayer.removeLayer(marker);
        if (!hidden.has(id) && !cameraLayer.hasLayer(marker)) cameraLayer.addLayer(marker);
      }
    }
    select.addEventListener("change", () => {
      const selected = layers.find(entry => entry.plan.id === select.value);
      if (selected) focusPlan(selected);
      else update();
    });
    map.on("moveend zoomend", update);
    update();
  }

  function paperMap(element, plan) {
    const bounds = L.latLngBounds([0,0], [plan.height,plan.width]);
    const map = L.map(element, {crs:L.CRS.Simple, minZoom:-8, maxZoom:5, zoomSnap:0.25, attributionControl:false});
    map.fitBounds(bounds);
    const layer = plan.tiled ? new TileOverlay(plan, (x,y) => L.latLng(plan.height-y,x), 1) : L.imageOverlay(imageUrl(plan), bounds);
    layer.addTo(map);
    return map;
  }

  function pointIcon(key) {
    return L.divIcon({className:"fp-point fp-point-" + key, html:key.toUpperCase(), iconSize:[24,24], iconAnchor:[12,12]});
  }

  function pointOnPlan(plan, latlng) {
    const x = latlng.lng, y = plan.height - latlng.lat;
    return x >= 0 && x <= plan.width && y >= 0 && y <= plan.height ? {x,y} : null;
  }

  function editor(addBase, center, defaultZoom) {
    const form = document.getElementById("fp-calibrate");
    if (!form) return;
    const plan = plans[0], fields = form.elements;
    const paper = paperMap(document.getElementById("fp-paper"), plan);
    const container = document.getElementById("fp-geo");
    const start = center();
    const map = L.map(container,{maxZoom:24}).setView([start.lat,start.lng],defaultZoom());
    void addBase(map, container);
    const paperMarks = L.layerGroup().addTo(paper);
    const mapMarks = L.layerGroup().addTo(map);
    let preview;
    function draw() {
      paperMarks.clearLayers();
      mapMarks.clearLayers();
      if (preview) { map.removeLayer(preview); preview = null; }
      const anchors = ["a","b"].map(key => {
        const p = Object.fromEntries(["x","y","lat","lng"].map(axis => [axis, number(fields[key + "_" + axis])]));
        if (Number.isFinite(p.x) && Number.isFinite(p.y)) L.marker([plan.height-p.y,p.x], {icon:pointIcon(key), interactive:false}).addTo(paperMarks);
        if (Number.isFinite(p.lat) && Number.isFinite(p.lng) && Math.abs(p.lat)<=85.051128 && Math.abs(p.lng)<=180) {
          L.marker([p.lat,p.lng], {icon:pointIcon(key), interactive:false}).addTo(mapMarks);
        }
        return p;
      });
      const geo = geometry(plan, anchors);
      if (geo) preview = geo.overlay(0.55).addTo(map);
      form.querySelector("button").disabled = !geo;
      return geo;
    }
    const selected = () => fields.point.value;
    paper.on("click", event => {
      const p = pointOnPlan(plan, event.latlng);
      if (!p) return;
      fields[selected()+"_x"].value = p.x.toFixed(3);
      fields[selected()+"_y"].value = p.y.toFixed(3);
      draw();
    });
    map.on("click", event => {
      fields[selected()+"_lat"].value = event.latlng.lat.toFixed(8);
      fields[selected()+"_lng"].value = event.latlng.wrap().lng.toFixed(8);
      draw();
    });
    for (const input of form.querySelectorAll('input[name$="_lat"],input[name$="_lng"]')) {
      input.addEventListener("input", draw);
      input.addEventListener("change", () => {
        const prefix = input.name.split("_")[0];
        const lat = number(fields[prefix+"_lat"]), lng = number(fields[prefix+"_lng"]);
        if (Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat)<=85.051128 && Math.abs(lng)<=180 &&
            !map.getBounds().contains([lat,lng])) map.setView([lat,lng],Math.max(map.getZoom(),18));
      });
    }
    const geo = draw();
    if (geo) map.fitBounds(geo.bounds,{padding:[22,22],maxZoom:24});
    const placement = document.getElementById("fp-place");
    if (placement && geo) placementEditor(plan, geo, placement);
  }

  function placementEditor(plan, geo, form) {
    const paper = paperMap(document.getElementById("fp-camera-map"), plan);
    const {camera: select, direction_deg: direction, view_angle_deg: angle} = form.elements;
    const save = form.querySelector('[value="place"]');
    const unplace = form.querySelector('[value="unplace"]');
    const pickCamera = form.querySelector('[data-pick-camera]');
    const hint = form.querySelector('[role="status"]');
    L.rectangle([[0,0], [plan.height,plan.width]], {
      color:"#666", weight:1, dashArray:"4 4", fill:false, interactive:false
    }).addTo(paper);
    const marks = L.layerGroup().addTo(paper);
    const preview = L.layerGroup();
    const sector = L.polygon([], {color:"#006876", weight:1.5, fillOpacity:0.22, interactive:false}).addTo(preview);
    const axis = L.polyline([], {color:"#006876", weight:2, dashArray:"5 4", interactive:false}).addTo(preview);
    const handle = L.marker([0,0], {draggable:true, keyboard:false, bubblingMouseEvents:false,
      icon:L.divIcon({className:"camera-direction-handle", iconSize:[22,22]})}).addTo(preview);
    let pending = null;
    let center = null;

    function renderSector(dragging = false) {
      const current = select.selectedOptions[0];
      const valid = center && direction.validity.valid && angle.validity.valid;
      const dirty = current && (direction.valueAsNumber !== Number(current.dataset.direction) || angle.valueAsNumber !== Number(current.dataset.angle));
      save.disabled = !valid || (!pending && !dirty);
      if (!valid) {
        preview.remove();
        return;
      }
      const origin = paper.project(center);
      const onArc = degrees => {
        // A stored bearing is clockwise from geographic north. The plan has its own rotation.
        const rad = (degrees - geo.rotationDeg) * Math.PI / 180;
        return paper.unproject(origin.add([64 * Math.sin(rad), -64 * Math.cos(rad)]));
      };
      const bearing = direction.valueAsNumber, width = angle.valueAsNumber;
      const steps = Math.ceil(width / 8);
      const arc = Array.from({length:steps + 1}, (_, i) => onArc(bearing - width / 2 + width * i / steps));
      const target = onArc(bearing);
      sector.setLatLngs([center, ...arc]);
      axis.setLatLngs([center, target]);
      if (!dragging) handle.setLatLng(target);
      if (!paper.hasLayer(preview)) preview.addTo(paper);
      sector.bringToBack();
    }

    handle.on("drag", () => {
      const offset = paper.project(handle.getLatLng()).subtract(paper.project(center));
      if (offset.distanceTo([0,0]) < 1) return;
      const bearing = Math.atan2(offset.x, -offset.y) * 180 / Math.PI + geo.rotationDeg;
      direction.value = (Math.round(bearing) + 360) % 360;
      renderSector(true);
    });
    handle.on("dragend", () => renderSector());
    paper.on("zoomend", () => renderSector());
    for (const field of [direction, angle]) field.addEventListener("input", () => renderSector());

    function drawMarkers() {
      marks.clearLayers();
      center = null;
      let selectedMarker;
      for (const option of select.options) {
        const selected = option.selected;
        const placed = option.dataset.lat && option.dataset.lng;
        const p = (selected && pending) || (placed ? geo.onImage(Number(option.dataset.lat), Number(option.dataset.lng)) : null);
        if (!p) continue;
        const label = document.createElement("span");
        label.textContent = option.dataset.name;
        const point = L.latLng(plan.height-p.y, p.x);
        if (selected) center = point;
        const marker = L.circleMarker(point, {bubblingMouseEvents:false, radius:selected ? 8 : 5, color:selected ? "#a73713" : "#006876", fillOpacity:1})
          .addTo(marks).bindTooltip(label);
        if (selected) selectedMarker = marker;
        marker.on("click", event => {
          if (select.value) {
            // Leaflet snaps clicks on small circle markers to the marker's centre.
            placeAt(paper.mouseEventToLatLng(event.originalEvent));
            return;
          }
          select.value = option.value;
          selectCamera();
        });
      }
      selectedMarker?.bringToFront();
      form.elements.x.value = pending?.x ?? "";
      form.elements.y.value = pending?.y ?? "";
      unplace.disabled = !select.selectedOptions[0]?.hasAttribute("data-lat");
      renderSector();
    }

    function selectCamera() {
      const option = select.selectedOptions[0];
      pending = null;
      pickCamera.disabled = !select.value;
      hint.textContent = select.value ? hint.dataset.place : hint.dataset.select;
      direction.disabled = angle.disabled = !select.value;
      direction.value = option?.dataset.direction ?? "";
      angle.value = option?.dataset.angle ?? "";
      drawMarkers();
    }
    // Omit unchanged settings so moving a marker preserves any concurrent angle edits.
    form.addEventListener("formdata", ({formData}) => {
      const option = select.selectedOptions[0];
      if (direction.valueAsNumber === Number(option?.dataset.direction)) formData.delete(direction.name);
      if (angle.valueAsNumber === Number(option?.dataset.angle)) formData.delete(angle.name);
    });
    pickCamera.addEventListener("click", () => {
      select.value = "";
      selectCamera();
      paper.getContainer().focus({preventScroll:true});
    });
    select.addEventListener("change", selectCamera);
    function placeAt(latlng) {
      if (!select.value) return;
      const point = pointOnPlan(plan, latlng);
      if (!point) {
        hint.textContent = hint.dataset.outside;
        return;
      }
      pending = point;
      hint.textContent = hint.dataset.pending;
      drawMarkers();
    }
    paper.on("click", event => placeAt(event.latlng));
    selectCamera();
  }

  window.SesameFloorPlans = {editor, showOnMap};
})();
