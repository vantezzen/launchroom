// A serverless function another host would run. launchroom warns about it.
export default function handler(request, response) {
    response.status(200).json({ ok: true });
}
