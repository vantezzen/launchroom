"""
URL configuration for mysite project.

The `urlpatterns` list routes URLs to views. For more information please see:
    https://docs.djangoproject.com/en/6.1/topics/http/urls/
Examples:
Function views
    1. Add an import:  from my_app import views
    2. Add a URL to urlpatterns:  path('', views.home, name='home')
Class-based views
    1. Add an import:  from other_app.views import Home
    2. Add a URL to urlpatterns:  path('', Home.as_view(), name='home')
Including another URLconf
    1. Import the include() function: from django.urls import include, path
    2. Add a URL to urlpatterns:  path('blog/', include('blog.urls'))
"""
from django.contrib import admin
from django.http import JsonResponse
from django.urls import path


def probe(request):
    # Diagnostic only (probe branch).
    return JsonResponse({
        "secure": request.is_secure(),
        "host": request.get_host(),
        "uri": request.build_absolute_uri("/"),
        "remoteAddr": request.META.get("REMOTE_ADDR"),
        "forwardedFor": request.META.get("HTTP_X_FORWARDED_FOR"),
        # https only when gunicorn trusts the peer (FORWARDED_ALLOW_IPS).
        "scheme": request.META.get("wsgi.url_scheme"),
    })


urlpatterns = [
    path('admin/', admin.site.urls),
    path('probe/', probe),
]
