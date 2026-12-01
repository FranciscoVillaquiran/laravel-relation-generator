function requestPath(prefix, endpoint, id) {
  let path = endpoint.path;
  for (const parameter of endpoint.parameters) {
    if (parameter.source !== "entity_id" || id === null || id === undefined || !["string", "number"].includes(typeof id)
      || (typeof id === "number" && !Number.isSafeInteger(id)) || String(id) === "" || [".", ".."].includes(String(id))) {
      throw new Error("Identificador de ruta inválido.");
    }
    path = path.replace(`{${parameter.name}}`, encodeURIComponent(String(id)));
  }
  return prefix + path;
}

function failure(status, body) {
  const messages = {
    404: "El registro ya no existe.",
    409: "La operación entra en conflicto con el estado actual.",
    422: "Revisa los datos del formulario.",
  };
  const error = Object.assign(new Error(messages[status] || (status >= 500 ? "Error del servidor." : "No se pudo completar la operación.")), { status });
  if (status === 422 && body?.errors && typeof body.errors === "object" && !Array.isArray(body.errors)) {
    error.fields = Object.fromEntries(Object.entries(body.errors).filter(([, values]) => Array.isArray(values) && values.every((value) => typeof value === "string")));
  }
  return error;
}

export function createHttpSource(metadata, fetcher = fetch) {
  async function request(endpoint, id, payload, responseExpected = true, entity = null) {
    const hasImageFile = payload && entity?.fields?.some((field) => field.storage === "cloudinary"
      && typeof Blob !== "undefined" && payload[field.name] instanceof Blob);
    let requestBody;
    let method = endpoint.method;
    let headers = { Accept: "application/json" };
    if (payload !== undefined && hasImageFile) {
      requestBody = new FormData();
      for (const [name, value] of Object.entries(payload)) {
        if (typeof Blob !== "undefined" && value instanceof Blob) requestBody.append(name, value);
        else if (Array.isArray(value)) requestBody.append(name, JSON.stringify(value));
        else if (value === null) requestBody.append(name, "");
        else if (value !== undefined) requestBody.append(name, typeof value === "object" ? JSON.stringify(value) : String(value));
      }
      if (method !== "POST") {
        requestBody.append("_method", method);
        method = "POST";
      }
    } else if (payload !== undefined) {
      headers["Content-Type"] = "application/json";
      requestBody = JSON.stringify(payload);
    }
    let response;
    try {
      response = await fetcher(requestPath(metadata.api_prefix, endpoint, id), {
        method,
        credentials: "omit",
        headers,
        ...(requestBody === undefined ? {} : { body: requestBody }),
      });
    } catch (error) {
      if (error instanceof TypeError) throw new Error("No se pudo conectar con el servidor.");
      throw error;
    }
    let text;
    try { text = await response.text(); }
    catch { throw new Error("No se pudo leer la respuesta del servidor."); }
    let body;
    if (text) {
      try { body = JSON.parse(text); }
      catch {
        if (response.ok && responseExpected) throw new Error("El servidor devolvió una respuesta JSON inválida.");
      }
    }
    if (!response.ok) throw failure(response.status, body);
    if (responseExpected && body === undefined) throw new Error("El servidor devolvió una respuesta vacía.");
    return body;
  }
  const record = (value) => {
    if (!value || typeof value !== "object" || Array.isArray(value)) throw new Error("El servidor no devolvió un registro JSON.");
    return value;
  };
  return {
    mode: "API mediante proxy de desarrollo",
    async list(entity, endpoint) {
      const value = await request(endpoint);
      if (!Array.isArray(value)) throw new Error(`La API no devolvió una lista JSON para ${entity.id}.`);
      return value;
    },
    async show(entity, id, endpoint) { return record(await request(endpoint, id)); },
    async create(entity, payload, endpoint) { return record(await request(endpoint, undefined, payload, true, entity)); },
    async update(entity, id, payload, endpoints) {
      const endpoint = endpoints.find((item) => item.method === "PATCH") || endpoints[0];
      return record(await request(endpoint, id, payload, true, entity));
    },
    async delete(entity, id, endpoint) { await request(endpoint, id, undefined, false); },
    async replaceLinks(relation, id, ids, endpoint) {
      await request(endpoint, id, { [endpoint.body_field]: ids });
    },
  };
}
