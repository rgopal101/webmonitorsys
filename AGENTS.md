# Architecture decisions

- Keep backend behavior in a portable PHP REST API using PDO/MySQL and same-origin cookie sessions; this lets the app run entirely on the user's VPS without a hosted database/auth service.